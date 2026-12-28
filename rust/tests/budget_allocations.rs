use app::enums::{BudgetPeriodType, RolloverType};
use app::models::{Budget, BudgetPeriod, BudgetTransaction, Category, Transaction, User};
use app::services::budget_allocations::{allocate_period, plan_next_period};
use app::services::budget_periods;
use app::services::budgets::{self, BudgetChanges};
use laravel::model::{create, update};
use laravel::testing::prelude::*;
use laravel::time::Timestamp;
use laravel::time::civil::Date;
use serde_json::{Value, json};

fn day(value: &str) -> Date {
    value.parse().expect("a Y-m-d date")
}

fn on(app: &Application, today: &str) {
    app.travel_to(format!("{today}T12:00:00Z").parse::<Timestamp>().expect("an instant"));
}

async fn planner() -> laravel::Result<User> {
    create!(User::factory() { onboarded_at: Some(laravel::now().timestamp()) }).await
}

async fn monthly(user: &User) -> laravel::Result<Budget> {
    create!(Budget::factory() {
        user_id: user.id,
        period_type: BudgetPeriodType::Monthly,
        period_start_day: Some(1),
        rollover_type: RolloverType::Reset,
    })
    .await
}

async fn month(budget: &Budget, start: &str, allocated_amount: i64) -> laravel::Result<BudgetPeriod> {
    create!(BudgetPeriod::factory() {
        budget_id: budget.id,
        start_date: day(start),
        end_date: day(start).last_of_month(),
        allocated_amount,
    })
    .await
}

async fn spend(period: &BudgetPeriod, amount: i64) -> laravel::Result<()> {
    let transaction = Transaction::factory().create().await?;
    create!(BudgetTransaction::factory() {
        transaction_id: transaction.id,
        budget_period_id: period.id,
        amount,
    })
    .await?;

    Ok(())
}

async fn regular(budget: &mut Budget, amount: i64) -> laravel::Result<()> {
    budgets::update(budget, BudgetChanges::default(), Some(amount)).await
}

async fn amounts(budget: &Budget) -> laravel::Result<Vec<(String, i64, Option<i64>)>> {
    Ok(budget
        .periods()
        .order_by(BudgetPeriod::start_date)
        .get()
        .await?
        .iter()
        .map(|period| {
            (
                period.start_date.to_string(),
                period.allocated_amount,
                period.regular_allocated_amount,
            )
        })
        .collect())
}

fn row(start: &str, allocated: i64, regular: Option<i64>) -> (String, i64, Option<i64>) {
    (start.to_owned(), allocated, regular)
}

#[laravel::test]
async fn a_one_off_january_keeps_its_amount_while_the_regular_one_moves(app: Application) -> laravel::Result<()> {
    for today in ["2026-12-20", "2027-01-15"] {
        on(&app, today);
        let mut budget = monthly(&planner().await?).await?;
        month(&budget, "2026-12-01", 50_000).await?;
        month(&budget, "2027-01-01", 50_000).await?;

        let set = allocate_period(&mut budget, day("2027-01-20"), Some(90_000)).await?;
        assert!(set.period.is_one_off());
        assert_eq!(
            (set.period.allocated_amount, set.period.regular_allocation()),
            (90_000, 50_000)
        );
        assert_eq!(set.following.start_date, day("2027-02-01"));
        assert_eq!(
            (set.following.allocated_amount, set.following.is_one_off()),
            (50_000, false)
        );

        regular(&mut budget, 60_000).await?;
        assert_eq!(
            amounts(&budget).await?[1..],
            [row("2027-01-01", 90_000, Some(60_000)), row("2027-02-01", 60_000, None)]
        );

        let reset = allocate_period(&mut budget, day("2027-01-20"), None).await?.period;
        assert_eq!((reset.allocated_amount, reset.is_one_off()), (60_000, false));
    }

    Ok(())
}

#[laravel::test]
async fn a_new_regular_amount_takes_the_period_in_progress_and_leaves_the_closed_ones(
    app: Application,
) -> laravel::Result<()> {
    on(&app, "2026-08-20");
    let mut budget = monthly(&planner().await?).await?;
    for start in ["2026-07-01", "2026-08-01", "2026-09-01"] {
        month(&budget, start, 1_000).await?;
    }

    regular(&mut budget, 2_500).await?;

    assert_eq!(
        amounts(&budget).await?,
        [
            row("2026-07-01", 1_000, None),
            row("2026-08-01", 2_500, None),
            row("2026-09-01", 2_500, None)
        ]
    );

    Ok(())
}

#[laravel::test]
async fn an_amount_equal_to_the_regular_one_is_no_exception(app: Application) -> laravel::Result<()> {
    on(&app, "2026-08-15");
    let mut budget = monthly(&planner().await?).await?;
    month(&budget, "2026-08-01", 40_000).await?;

    assert!(
        !allocate_period(&mut budget, day("2026-08-15"), Some(40_000))
            .await?
            .period
            .is_one_off()
    );

    allocate_period(&mut budget, day("2026-09-01"), Some(70_000)).await?;
    assert!(
        !allocate_period(&mut budget, day("2026-09-01"), Some(40_000))
            .await?
            .period
            .is_one_off()
    );

    allocate_period(&mut budget, day("2026-10-01"), Some(70_000)).await?;
    regular(&mut budget, 70_000).await?;
    assert_eq!(amounts(&budget).await?[2], row("2026-10-01", 70_000, None));

    Ok(())
}

#[laravel::test]
async fn a_one_off_amount_far_ahead_opens_every_period_on_the_way(app: Application) -> laravel::Result<()> {
    on(&app, "2026-08-15");
    let mut budget = monthly(&planner().await?).await?;
    month(&budget, "2026-08-01", 40_000).await?;
    month(&budget, "2026-11-01", 40_000).await?;

    allocate_period(&mut budget, day("2026-12-10"), Some(70_000)).await?;

    assert_eq!(
        amounts(&budget).await?,
        [
            row("2026-08-01", 40_000, None),
            row("2026-09-01", 40_000, None),
            row("2026-10-01", 40_000, None),
            row("2026-11-01", 40_000, None),
            row("2026-12-01", 70_000, Some(40_000)),
            row("2027-01-01", 40_000, None),
        ]
    );

    Ok(())
}

#[laravel::test]
async fn a_one_off_amount_opens_the_period_in_progress_when_the_chain_stopped_short(
    app: Application,
) -> laravel::Result<()> {
    on(&app, "2026-08-15");
    let mut budget = monthly(&planner().await?).await?;
    month(&budget, "2026-07-01", 40_000).await?;

    allocate_period(&mut budget, day("2026-08-15"), Some(70_000)).await?;

    assert_eq!(
        amounts(&budget).await?,
        [
            row("2026-07-01", 40_000, None),
            row("2026-08-01", 70_000, Some(40_000)),
            row("2026-09-01", 40_000, None)
        ]
    );

    Ok(())
}

#[laravel::test]
async fn closed_periods_far_ones_and_archived_budgets_take_no_one_off_amount(app: Application) -> laravel::Result<()> {
    on(&app, "2026-08-15");
    let mut budget = monthly(&planner().await?).await?;
    month(&budget, "2026-07-01", 40_000).await?;
    month(&budget, "2026-08-01", 40_000).await?;

    for refused in ["2026-07-31", "2027-08-16"] {
        assert!(allocate_period(&mut budget, day(refused), Some(70_000)).await.is_err());
        assert_eq!(budget.periods().count().await?, 2, "{refused}");
    }
    assert!(
        allocate_period(&mut budget, day("2027-08-15"), Some(70_000))
            .await
            .is_ok()
    );

    let mut stale = budget.clone();
    update!(budget {
        archived_at: Some(laravel::now().timestamp())
    })
    .await?;
    assert!(
        allocate_period(&mut stale, day("2026-08-15"), Some(70_000))
            .await
            .is_err()
    );
    assert!(regular(&mut stale, 70_000).await.is_err());
    assert_eq!(amounts(&budget).await?[1], row("2026-08-01", 40_000, None));

    Ok(())
}

#[laravel::test]
async fn periods_opened_after_a_one_off_one_start_from_its_regular_amount(app: Application) -> laravel::Result<()> {
    on(&app, "2026-07-15");
    let user = planner().await?;
    for closes in [true, false] {
        let mut budget = monthly(&user).await?;
        let mut july = month(&budget, "2026-07-01", 70_000).await?;
        update!(july {
            regular_allocated_amount: Some(40_000_i64)
        })
        .await?;

        if closes {
            budget_periods::close_period(&mut budget, &july).await?;
        } else {
            budget_periods::generate_period(&mut budget, None, None, false).await?;
        }

        assert_eq!(
            amounts(&budget).await?,
            [row("2026-07-01", 70_000, Some(40_000)), row("2026-08-01", 40_000, None)]
        );
    }

    Ok(())
}

async fn alerts_sent(period: &BudgetPeriod) -> laravel::Result<(bool, bool)> {
    let period = BudgetPeriod::find_or_fail(period.id).await?;

    Ok((period.close_to_limit_notified, period.over_limit_notified))
}

#[laravel::test]
async fn a_one_off_limit_rearms_the_alerts_it_leaves_behind(app: Application) -> laravel::Result<()> {
    on(&app, "2026-08-15");
    let mut budget = monthly(&planner().await?).await?;
    let mut august = month(&budget, "2026-08-01", 1_000).await?;
    spend(&august, 950).await?;
    update!(august {
        close_to_limit_notified: true
    })
    .await?;

    allocate_period(&mut budget, day("2026-08-20"), Some(2_000)).await?;
    assert_eq!(alerts_sent(&august).await?, (false, false));
    allocate_period(&mut budget, day("2026-08-20"), Some(900)).await?;
    assert_eq!(alerts_sent(&august).await?, (true, true));

    Ok(())
}

#[laravel::test]
async fn planning_moves_the_period_right_after_the_one_in_progress_and_no_other(
    app: Application,
) -> laravel::Result<()> {
    on(&app, "2026-07-30");
    let user = planner().await?;
    let mut budget = monthly(&user).await?;
    let july = month(&budget, "2026-07-01", 40_000).await?;
    let august = month(&budget, "2026-08-01", 40_000).await?;
    let september = month(&budget, "2026-09-01", 40_000).await?;
    let other = month(&monthly(&user).await?, "2026-08-01", 40_000).await?;

    for refused in [&july, &september, &other] {
        assert!(plan_next_period(&mut budget, refused.id, 45_000).await.is_err());
    }
    plan_next_period(&mut budget, august.id, 45_000).await?;

    assert_eq!(
        amounts(&budget).await?,
        [
            row("2026-07-01", 40_000, None),
            row("2026-08-01", 45_000, Some(40_000)),
            row("2026-09-01", 40_000, None)
        ]
    );

    Ok(())
}

#[laravel::test]
async fn the_pages_show_and_plan_only_the_next_period(app: Application) -> laravel::Result<()> {
    on(&app, "2026-07-30");
    let user = planner().await?;
    let mut budget = monthly(&user).await?;
    let july = month(&budget, "2026-07-01", 40_000).await?;
    let august = month(&budget, "2026-08-01", 40_000).await?;
    let september = month(&budget, "2026-09-01", 40_000).await?;
    let url = |period: &BudgetPeriod| format!("/budgets/{}?period={}", budget.id, period.id);
    let plan_url = |period: &BudgetPeriod| format!("/budgets/{}/periods/{}", budget.id, period.id);

    app.get("/budgets")
        .acting_as(&user)
        .await
        .assert_ok()
        .assert_inertia()
        .satisfies("budgets", |budgets: Vec<Value>| {
            budgets[0]["periods"][0]["id"] == json!(july.id)
                && budgets[0]["next_planning_period"]
                    == json!({
                        "id": august.id,
                        "start_date": "2026-08-01",
                        "end_date": "2026-08-31",
                        "allocated_amount": 40_000,
                    })
        });
    app.get(format!("/budgets/{}", budget.id))
        .acting_as(&user)
        .await
        .assert_ok()
        .assert_inertia()
        .satisfies("is_planning_period", |planning: bool| !planning)
        .satisfies("nextPeriod", |next: Value| next["id"] == json!(august.id));
    app.get(url(&august))
        .acting_as(&user)
        .await
        .assert_ok()
        .assert_inertia()
        .satisfies("is_planning_period", |planning: bool| planning)
        .satisfies("currentPeriod", |period: Value| period["id"] == json!(august.id))
        .satisfies("previousPeriod", |period: Value| period["id"] == json!(july.id))
        .satisfies("nextPeriod", |next: Value| next.is_null());
    app.get(url(&september)).acting_as(&user).await.assert_not_found();

    app.patch(plan_url(&august))
        .acting_as(&user)
        .json(json!({ "allocated_amount": 45_000 }))
        .await
        .assert_redirect_to(format!("http://localhost{}", url(&august)));
    app.get(url(&august))
        .acting_as(&user)
        .await
        .assert_ok()
        .assert_inertia()
        .satisfies("currentPeriod", |period: Value| {
            period["allocated_amount"] == 45_000 && period["regular_allocated_amount"] == 40_000
        });
    app.patch(plan_url(&august))
        .acting_as(&user)
        .json(json!({ "allocated_amount": -1 }))
        .await
        .assert_invalid(&["allocated_amount"]);
    app.patch(plan_url(&september))
        .acting_as(&user)
        .json(json!({ "allocated_amount": 1 }))
        .await
        .assert_not_found();
    app.patch(plan_url(&august))
        .acting_as(&planner().await?)
        .json(json!({ "allocated_amount": 1 }))
        .await
        .assert_forbidden();

    budgets::archive(&mut budget).await?;
    app.get(format!("/budgets/{}?period={}", budget.id, august.id))
        .acting_as(&user)
        .await
        .assert_not_found();
    app.patch(format!("/budgets/{}/periods/{}", budget.id, august.id))
        .acting_as(&user)
        .json(json!({ "allocated_amount": 1 }))
        .await
        .assert_forbidden();
    assert_eq!(amounts(&budget).await?[1].1, 45_000);

    Ok(())
}

#[laravel::test]
async fn the_pages_refuse_the_amounts_the_api_refuses(app: Application) -> laravel::Result<()> {
    on(&app, "2026-07-30");
    let user = planner().await?;
    let category = create!(Category::factory() { user_id: user.id }).await?;
    let largest = Budget::MAX_ALLOCATED_AMOUNT;
    let send = async |method: &str, url: String, amount: i64| {
        let request = match method {
            "post" => app.post(url),
            _ => app.patch(url),
        };
        request
            .acting_as(&user)
            .json(json!({
                "name": "Groceries",
                "period_type": "monthly",
                "period_start_day": 1,
                "rollover_type": "reset",
                "category_ids": [category.id],
                "allocated_amount": amount,
            }))
            .await
    };

    for _ in 0..2 {
        send("post", "/budgets".to_owned(), largest).await.assert_redirect();
    }
    let budget = Budget::query()
        .filter(Budget::user_id.eq(user.id))
        .first()
        .await?
        .expect("a budget");
    let august = month(&budget, "2026-08-01", largest).await?;
    for (method, url) in [
        ("post", "/budgets".to_owned()),
        ("patch", format!("/budgets/{}", budget.id)),
        ("patch", format!("/budgets/{}/periods/{}", budget.id, august.id)),
    ] {
        send(method, url, largest + 1)
            .await
            .assert_invalid(&["allocated_amount"]);
    }

    app.get("/budgets")
        .acting_as(&user)
        .await
        .assert_ok()
        .assert_inertia()
        .satisfies("budgetSummary", |summary: Value| {
            summary["total_allocated"] == json!(2 * largest)
        });

    Ok(())
}

#[laravel::test]
async fn the_summary_adds_up_the_running_budgets_with_the_catch_all_apart(app: Application) -> laravel::Result<()> {
    on(&app, "2026-08-20");
    let user = planner().await?;
    for (allocated, spent, carried_over_amount) in [(10_000, 8_999, 0), (10_000, 9_000, 0), (10_000, 13_500, 5_000)] {
        let mut period = month(&monthly(&user).await?, "2026-08-01", allocated).await?;
        update!(period {
            carried_over_amount: carried_over_amount
        })
        .await?;
        spend(&period, spent).await?;
    }
    let quarterly = create!(Budget::factory().quarterly() { user_id: user.id }).await?;
    create!(BudgetPeriod::factory() {
        budget_id: quarterly.id,
        start_date: day("2026-07-01"),
        end_date: day("2026-09-30"),
        allocated_amount: 90_000,
    })
    .await?;
    let catch_all = create!(Budget::factory().monthly().catch_all() { user_id: user.id }).await?;
    month(&catch_all, "2026-08-01", 50_000).await?;
    let archived = create!(Budget::factory().monthly().archived() { user_id: user.id }).await?;
    month(&archived, "2026-08-01", 70_000).await?;

    app.get("/budgets")
        .acting_as(&user)
        .await
        .assert_ok()
        .assert_inertia()
        .satisfies("budgetSummary", |summary: Value| {
            assert_eq!(
                summary,
                json!({
                    "budgets_count": 4,
                    "total_allocated": 120_000,
                    "total_available": 120_000,
                    "total_spent": 31_499,
                    "total_remaining": 88_501,
                    "percentage_used": 26.2,
                    "status": "on_track",
                    "over_limit_count": 1,
                    "close_to_limit_count": 1,
                    "groups": [
                        {
                            "period_type": "monthly",
                            "budgets_count": 3,
                            "total_allocated": 30_000,
                            "total_available": 30_000,
                            "total_spent": 31_499,
                            "total_remaining": -1_499,
                            "percentage_used": 105.0,
                            "status": "over_limit",
                            "over_limit_count": 1,
                            "close_to_limit_count": 1,
                        },
                        {
                            "period_type": "quarterly",
                            "budgets_count": 1,
                            "total_allocated": 90_000,
                            "total_available": 90_000,
                            "total_spent": 0,
                            "total_remaining": 90_000,
                            "percentage_used": 0.0,
                            "status": "on_track",
                            "over_limit_count": 0,
                            "close_to_limit_count": 0,
                        },
                    ],
                    "catch_all": {
                        "budgets_count": 1,
                        "total_allocated": 50_000,
                        "total_available": 50_000,
                        "total_spent": 0,
                        "total_remaining": 50_000,
                        "percentage_used": 0.0,
                        "status": "on_track",
                        "over_limit_count": 0,
                        "close_to_limit_count": 0,
                    },
                })
            );

            true
        });

    Ok(())
}
