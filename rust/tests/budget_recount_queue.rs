use std::sync::Arc;
use std::sync::atomic::{AtomicBool, Ordering};

use app::enums::CategoryType;
use app::jobs::budgets::RecountBudget;
use app::models::{Account, Budget, BudgetPeriod, BudgetTransaction, Category, Transaction, User};
use app::services::budgets::{self, BudgetChanges};
use laravel::db;
use laravel::model::{create, update};
use laravel::str::Uuid;
use laravel::testing::prelude::*;
use laravel::time::Timestamp;
use laravel::time::civil::date;

use crate::support::fail_queries;

fn queued_in_the_database() -> Application {
    app::testing::configure()
        .with_env("QUEUE_CONNECTION", "database")
        .create()
}

fn at(app: &Application, time: &str) {
    app.travel_to(
        format!("2026-08-15T{time}:00Z")
            .parse::<Timestamp>()
            .expect("an instant"),
    );
}

struct World {
    user: User,
    budget: Budget,
    period: BudgetPeriod,
    travel: Category,
}

async fn world(app: &Application) -> laravel::Result<World> {
    at(app, "12:00");
    let user = create!(User::factory() { currency_code: "USD" }).await?;
    let budget = create!(Budget::factory().monthly() { user_id: user.id, period_start_day: Some(1) }).await?;
    let food = create!(Category::factory() { user_id: user.id }).await?;
    budget.categories().attach(food.id).await?;
    let travel = create!(Category::factory() { user_id: user.id, r#type: CategoryType::Expense }).await?;
    let period = create!(BudgetPeriod::factory() {
        budget_id: budget.id,
        start_date: date(2026, 8, 1),
        end_date: date(2026, 8, 31),
        allocated_amount: 50_000,
    })
    .await?;

    Ok(World {
        user,
        budget,
        period,
        travel,
    })
}

impl World {
    async fn spend_on_travel(&self) -> laravel::Result<Transaction> {
        let account = create!(Account::factory() { user_id: self.user.id, currency_code: "USD" }).await?;

        create!(Transaction::factory() {
            user_id: self.user.id,
            account_id: account.id,
            category_id: Some(self.travel.id),
            transaction_date: date(2026, 8, 10),
            amount: -500,
            currency_code: "USD",
        })
        .await
    }

    async fn stored(&self) -> laravel::Result<BudgetPeriod> {
        BudgetPeriod::find_or_fail(self.period.id).await
    }

    async fn flag(&self) -> laravel::Result<()> {
        let mut period = self.stored().await?;
        update!(period {
            processing_historical: true
        })
        .await?;

        Ok(())
    }

    async fn track_travel(&mut self, amount: Option<i64>) -> laravel::Result<()> {
        let changes = BudgetChanges {
            category_ids: Some(vec![self.travel.id]),
            ..BudgetChanges::default()
        };

        budgets::update(&mut self.budget, changes, amount).await
    }
}

async fn sweep(app: &Application) {
    app.command("budgets:recount-overdue").await.assert_successful();
}

async fn queued() -> laravel::Result<u64> {
    db::table("jobs").count().await
}

#[laravel::test(app = queued_in_the_database)]
async fn an_edit_is_saved_whole_when_its_recount_cannot_be_queued(app: Application) -> laravel::Result<()> {
    let mut world = world(&app).await?;
    let spent = world.spend_on_travel().await?;
    let queue_is_down = Arc::new(AtomicBool::new(true));
    let down = Arc::clone(&queue_is_down);
    fail_queries(move |sql| down.load(Ordering::Relaxed) && sql.contains("into `jobs`"));

    world.track_travel(Some(90_000)).await?;

    let period = world.stored().await?;
    assert_eq!((period.allocated_amount, period.processing_historical), (90_000, true));
    assert_eq!(world.budget.categories().pluck(Category::id).await?, [world.travel.id]);
    assert_eq!(queued().await?, 0);

    queue_is_down.store(false, Ordering::Relaxed);
    at(&app, "12:31");
    sweep(&app).await;
    assert_eq!(queued().await?, 1);
    app.job(RecountBudget {
        budget_id: world.budget.id,
    })
    .await
    .assert_succeeded();

    assert!(!world.stored().await?.processing_historical);
    let counted: Vec<Uuid> = BudgetTransaction::query()
        .filter(BudgetTransaction::budget_period_id.eq(world.period.id))
        .pluck(BudgetTransaction::transaction_id)
        .await?;
    assert_eq!(counted, [spent.id]);

    Ok(())
}

#[laravel::test]
async fn a_flag_left_up_is_recounted_once_it_is_overdue(app: Application) -> laravel::Result<()> {
    let world = world(&app).await?;
    world.flag().await?;

    at(&app, "12:29");
    sweep(&app).await;
    assert!(world.stored().await?.processing_historical);

    at(&app, "12:30");
    sweep(&app).await;
    assert!(!world.stored().await?.processing_historical);

    Ok(())
}

#[laravel::test]
async fn a_recount_already_queued_is_not_doubled(app: Application) -> laravel::Result<()> {
    let mut edited = world(&app).await?;
    let left_up = world(&app).await?;
    left_up.flag().await?;
    let queue = laravel::queue::fake();
    edited.track_travel(None).await?;
    queue.assert_pushed_times::<RecountBudget>(1);

    for time in ["13:00", "13:10", "14:00", "15:00"] {
        at(&app, time);
        sweep(&app).await;
        queue.assert_pushed_times::<RecountBudget>(2);
    }

    Ok(())
}

#[laravel::test]
async fn a_recount_out_of_tries_leaves_the_flag_for_the_next_sweep(app: Application) -> laravel::Result<()> {
    let world = world(&app).await?;
    world.flag().await?;
    at(&app, "12:30");
    let broken = Arc::new(AtomicBool::new(true));
    let breaks = Arc::clone(&broken);
    fail_queries(move |sql| breaks.load(Ordering::Relaxed) && sql.contains("from `budget_transactions`"));

    sweep(&app).await;
    assert!(world.stored().await?.processing_historical);

    broken.store(false, Ordering::Relaxed);
    at(&app, "12:40");
    sweep(&app).await;
    assert!(world.stored().await?.processing_historical, "tried again too soon");
    at(&app, "13:00");
    sweep(&app).await;
    assert!(!world.stored().await?.processing_historical);

    Ok(())
}

#[laravel::test]
async fn an_archived_budget_is_settled_and_a_deleted_one_left_alone(app: Application) -> laravel::Result<()> {
    let mut archived = world(&app).await?;
    let mut deleted = world(&app).await?;
    archived.flag().await?;
    deleted.flag().await?;
    let now = laravel::now().timestamp();
    update!(archived.budget { archived_at: Some(now) }).await?;
    update!(deleted.budget { deleted_at: Some(now) }).await?;

    at(&app, "13:00");
    sweep(&app).await;
    assert!(!archived.stored().await?.processing_historical);

    let queue = laravel::queue::fake();
    at(&app, "14:00");
    sweep(&app).await;
    queue.assert_nothing_pushed();

    Ok(())
}
