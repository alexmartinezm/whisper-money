use app::enums::CategoryType;
use app::jobs::budgets::RecountBudget;
use app::jobs::{AssignHistoricalTransactionsToBudget, RebuildCatchAllBudgetPeriods};
use app::models::{Account, Budget, BudgetPeriod, BudgetTransaction, Category, Label, Transaction, User};
use app::services::budget_transactions::BudgetTransactions;
use app::services::budgets::{self, BudgetChanges};
use laravel::model::{create, update};
use laravel::prelude::*;
use laravel::str::Uuid;
use laravel::testing::prelude::*;
use laravel::time::Timestamp;
use laravel::time::civil::{Date, date};
use serde_json::json;

struct World {
    user: User,
    account: Account,
    food: Category,
    travel: Category,
    budget: Budget,
    july: BudgetPeriod,
    august: BudgetPeriod,
}

async fn world(app: &Application) -> laravel::Result<World> {
    app.travel_to("2026-08-15T12:00:00Z".parse::<Timestamp>()?);
    let user = create!(User::factory() {
        currency_code: "USD",
        onboarded_at: Some(laravel::now().timestamp()),
    })
    .await?;
    let account = create!(Account::factory() { user_id: user.id, currency_code: "USD" }).await?;
    let food = category(&user).await?;
    let travel = category(&user).await?;
    let budget = create!(Budget::factory().monthly() { user_id: user.id, period_start_day: Some(1) }).await?;
    budget.categories().attach(food.id).await?;
    let july = month(&budget, date(2026, 7, 1)).await?;
    let august = month(&budget, date(2026, 8, 1)).await?;

    Ok(World {
        user,
        account,
        food,
        travel,
        budget,
        july,
        august,
    })
}

async fn category(user: &User) -> laravel::Result<Category> {
    create!(Category::factory() { user_id: user.id, r#type: CategoryType::Expense }).await
}

async fn month(budget: &Budget, start_date: Date) -> laravel::Result<BudgetPeriod> {
    create!(BudgetPeriod::factory() {
        budget_id: budget.id,
        start_date,
        end_date: start_date.last_of_month(),
        allocated_amount: 100_000,
        processing_historical: false,
    })
    .await
}

impl World {
    async fn spend(&self, category: &Category, day: Date, amount: i64) -> laravel::Result<Transaction> {
        let transaction = create!(Transaction::factory() {
            user_id: self.user.id,
            account_id: self.account.id,
            category_id: Some(category.id),
            transaction_date: day,
            amount: -amount,
            currency_code: "USD",
        })
        .await?;
        BudgetTransactions::default()
            .assign_transaction(transaction.clone(), false)
            .await?;

        Ok(transaction)
    }

    fn recount(&self) -> RecountBudget {
        RecountBudget {
            budget_id: self.budget.id,
        }
    }

    async fn track(&mut self, category_ids: &[Uuid]) -> laravel::Result<()> {
        budgets::update(&mut self.budget, categories(category_ids), None).await
    }
}

fn categories(ids: &[Uuid]) -> BudgetChanges {
    BudgetChanges {
        category_ids: Some(ids.to_vec()),
        ..BudgetChanges::default()
    }
}

async fn held(period: &BudgetPeriod) -> laravel::Result<Vec<(Uuid, i64)>> {
    Ok(BudgetTransaction::query()
        .filter(BudgetTransaction::budget_period_id.eq(period.id))
        .get()
        .await?
        .iter()
        .map(|row| (row.transaction_id, row.amount))
        .collect())
}

async fn processing(period: &BudgetPeriod) -> laravel::Result<bool> {
    Ok(BudgetPeriod::find_or_fail(period.id).await?.processing_historical)
}

async fn tracked(budget: &Budget) -> laravel::Result<(Vec<Uuid>, Vec<Uuid>)> {
    Ok((
        budget.categories().pluck(Category::id).await?,
        budget.labels().pluck(Label::id).await?,
    ))
}

#[laravel::test]
async fn new_tracking_recounts_the_open_periods_and_keeps_the_closed_ones(app: Application) -> laravel::Result<()> {
    let mut world = world(&app).await?;
    let september = month(&world.budget, date(2026, 9, 1)).await?;
    let closed = world.spend(&world.food, date(2026, 7, 31), 500).await?;
    world.spend(&world.food, date(2026, 8, 1), 700).await?;
    world.spend(&world.food, date(2026, 9, 2), 800).await?;
    let current = world.spend(&world.travel, date(2026, 8, 31), 900).await?;
    world.spend(&world.travel, date(2026, 7, 10), 600).await?;

    let travel = world.travel.id;
    world.track(&[travel]).await?;

    assert_eq!(held(&world.july).await?, [(closed.id, 500)]);
    assert_eq!(held(&world.august).await?, [(current.id, 900)]);
    assert_eq!(held(&september).await?, []);
    assert!(!processing(&world.august).await?);

    Ok(())
}

#[laravel::test]
async fn new_tracking_flags_the_open_periods_until_the_recount_ends(app: Application) -> laravel::Result<()> {
    let mut world = world(&app).await?;
    let travel = world.travel.id;
    {
        let queue = laravel::queue::fake();
        world.track(&[travel]).await?;

        assert!(processing(&world.august).await?);
        assert!(!processing(&world.july).await?);
        queue.assert_pushed_times::<RecountBudget>(1);
    }
    app.travel_to("2026-09-01T12:00:00Z".parse::<Timestamp>()?);
    let queue = laravel::queue::fake();

    app.job(world.recount()).await.assert_succeeded();

    assert!(!processing(&world.august).await?);
    queue.assert_pushed_where::<RebuildCatchAllBudgetPeriods>(|job| job.from == "2026-08-31" && job.to == "2026-08-31");

    Ok(())
}

#[laravel::test]
async fn a_closed_period_still_waiting_for_its_backfill_ends_on_the_older_tracking(
    app: Application,
) -> laravel::Result<()> {
    let mut world = world(&app).await?;
    let counted = world.spend(&world.food, date(2026, 7, 10), 400).await?;
    let missing = world.spend(&world.food, date(2026, 7, 31), 500).await?;
    world.spend(&world.travel, date(2026, 7, 12), 600).await?;
    BudgetTransactions::unassign_transaction(&missing).await?;
    update!(world.july {
        processing_historical: true
    })
    .await?;
    let backfill = AssignHistoricalTransactionsToBudget {
        budget: world.budget.clone(),
        period: world.july.clone(),
    };

    let travel = world.travel.id;
    world.track(&[travel]).await?;
    app.job(world.recount()).await.assert_succeeded();
    app.job(backfill).await.assert_succeeded();
    app.travel_to("2026-08-15T13:00:00Z".parse::<Timestamp>()?);
    app.command("budgets:recount-overdue").await.assert_successful();

    let mut july = held(&world.july).await?;
    july.sort_unstable();
    let mut expected = vec![(counted.id, 400), (missing.id, 500)];
    expected.sort_unstable();
    assert_eq!(july, expected);
    assert!(!processing(&world.july).await?);

    Ok(())
}

#[laravel::test]
async fn the_same_tracking_changes_nothing(app: Application) -> laravel::Result<()> {
    let mut world = world(&app).await?;
    let queue = laravel::queue::fake();

    let changes = BudgetChanges {
        name: Some("Renamed".to_owned()),
        label_ids: Some(Vec::new()),
        ..categories(&[world.food.id])
    };
    budgets::update(&mut world.budget, changes, None).await?;

    assert_eq!(Budget::find_or_fail(world.budget.id).await?.name, "Renamed");
    assert!(!processing(&world.august).await?);
    queue.assert_nothing_pushed();

    Ok(())
}

#[laravel::test]
async fn the_running_catch_all_swaps_what_the_budget_takes_and_leaves(app: Application) -> laravel::Result<()> {
    let mut world = world(&app).await?;
    let catch_all = create!(Budget::factory().monthly().catch_all() { user_id: world.user.id }).await?;
    let closed = month(&catch_all, date(2026, 7, 1)).await?;
    let current = month(&catch_all, date(2026, 8, 1)).await?;
    let old = world.spend(&world.travel, date(2026, 7, 10), 300).await?;
    let food = world.spend(&world.food, date(2026, 8, 10), 400).await?;
    let travel = world.spend(&world.travel, date(2026, 8, 11), 600).await?;
    assert_eq!(held(&current).await?, [(travel.id, 600)]);

    let id = world.travel.id;
    world.track(&[id]).await?;

    assert_eq!(held(&world.august).await?, [(travel.id, 600)]);
    assert_eq!(held(&current).await?, [(food.id, 400)]);
    assert_eq!(held(&closed).await?, [(old.id, 300)]);
    assert!(!processing(&current).await?);

    Ok(())
}

#[laravel::test]
async fn one_run_counts_the_last_of_two_edits(app: Application) -> laravel::Result<()> {
    let mut world = world(&app).await?;
    world.spend(&world.food, date(2026, 8, 10), 400).await?;
    let travel = world.spend(&world.travel, date(2026, 8, 11), 600).await?;
    let third = category(&world.user).await?;
    world.spend(&third, date(2026, 8, 12), 800).await?;
    {
        let queue = laravel::queue::fake();
        world.track(&[third.id]).await?;
        let travel = world.travel.id;
        world.track(&[travel]).await?;
        queue.assert_pushed_times::<RecountBudget>(1);
    }

    for _ in 0..2 {
        app.job(world.recount()).await.assert_succeeded();

        assert_eq!(held(&world.august).await?, [(travel.id, 600)]);
        assert!(!processing(&world.august).await?);
    }

    Ok(())
}

#[laravel::test]
async fn a_backfill_leaves_no_row_of_what_the_budget_stopped_tracking(app: Application) -> laravel::Result<()> {
    let mut world = world(&app).await?;
    world.spend(&world.food, date(2026, 8, 10), 400).await?;
    let backfill = AssignHistoricalTransactionsToBudget {
        budget: world.budget.clone(),
        period: world.august.clone(),
    };
    {
        let _queue = laravel::queue::fake();
        let travel = world.travel.id;
        world.track(&[travel]).await?;
    }

    app.job(backfill).await.assert_succeeded();

    assert_eq!(held(&world.august).await?, []);

    Ok(())
}

#[laravel::test]
async fn a_recount_after_the_archive_day_does_not_count_past_it(app: Application) -> laravel::Result<()> {
    let mut world = world(&app).await?;
    let before = world.spend(&world.travel, date(2026, 8, 14), 600).await?;
    world.spend(&world.travel, date(2026, 8, 15), 700).await?;
    {
        let _queue = laravel::queue::fake();
        let travel = world.travel.id;
        world.track(&[travel]).await?;
        budgets::archive(&mut world.budget).await?;
    }

    app.job(world.recount()).await.assert_succeeded();

    assert_eq!(held(&world.august).await?, [(before.id, 600)]);

    Ok(())
}

#[laravel::test]
async fn an_archived_label_may_stay_but_not_join(app: Application) -> laravel::Result<()> {
    let mut world = world(&app).await?;
    let _queue = laravel::queue::fake();
    let archived =
        || create!(Label::factory() { user_id: world.user.id, archived_at: Some(laravel::now().timestamp()) });
    let kept = archived().await?;
    let new = archived().await?;
    world.budget.labels().attach(kept.id).await?;
    let labels = |ids: &[Uuid]| BudgetChanges {
        label_ids: Some(ids.to_vec()),
        ..BudgetChanges::default()
    };

    assert!(
        budgets::update(&mut world.budget, labels(&[kept.id, new.id]), None)
            .await
            .is_err()
    );
    let changes = BudgetChanges {
        category_ids: Some(vec![world.travel.id]),
        ..labels(&[kept.id])
    };
    budgets::update(&mut world.budget, changes, None).await?;

    assert_eq!(tracked(&world.budget).await?, (vec![world.travel.id], vec![kept.id]));

    Ok(())
}

#[laravel::test]
async fn the_form_replaces_the_lists_it_sends_and_keeps_the_others(app: Application) -> laravel::Result<()> {
    let world = world(&app).await?;
    let _queue = laravel::queue::fake();
    let label = create!(Label::factory() { user_id: world.user.id }).await?;
    let strangers = category(&User::factory().create().await?).await?;
    let send = async |body| {
        app.patch(format!("/budgets/{}", world.budget.id))
            .acting_as(&world.user)
            .json(body)
            .await
    };

    send(json!({ "category_ids": [world.travel.id], "label_ids": [label.id] }))
        .await
        .assert_redirect();
    assert_eq!(tracked(&world.budget).await?, (vec![world.travel.id], vec![label.id]));

    send(json!({ "category_ids": [] })).await.assert_redirect();
    assert_eq!(tracked(&world.budget).await?, (vec![], vec![label.id]));

    send(json!({ "label_ids": [] }))
        .await
        .assert_invalid_messages(&[("selection", "You must select at least one category or label.")]);
    send(json!({ "category_ids": [strangers.id] }))
        .await
        .assert_invalid_messages(&[("category_ids.0", "The selected category_ids.0 is invalid.")]);
    assert_eq!(tracked(&world.budget).await?, (vec![], vec![label.id]));

    let mut budget = world.budget.clone();
    update!(budget { is_catch_all: true }).await?;
    send(json!({ "category_ids": [world.food.id] }))
        .await
        .assert_invalid_messages(&[("tracking", "A catch-all budget cannot have categories or labels.")]);

    Ok(())
}
