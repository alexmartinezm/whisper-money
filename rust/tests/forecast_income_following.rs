//! A pass-through account: every income that lands in it is moved on to a savings account the same
//! day or the day after, and only a small float stays for the business spend. Landed whole on one
//! day, the month's transfers fell before the last income of the month, so the forecast drew a
//! negative balance nobody would ever see and offered a transfer to cover it.
//!
//! The clock is fixed on 9 Dec 2026, with 752.00 in the account.

use app::enums::{AccountType, CategoryType, ForecastFrequency};
use app::models::{Account, Budget, BudgetPeriod, Category, ForecastAccountSetting, ForecastItem, ForecastMatch, User};
use app::services::forecast::following::share_of;
use app::services::forecast::plan::{self, ForecastPlan};
use app::services::forecast::transfers::TransferEstimate;
use app::services::forecast::{alerts, presenter, rest_of_month};
use laravel::model::create;
use laravel::testing::prelude::*;
use laravel::time::Timestamp;
use serde_json::{Value, json};

use crate::support::forecast_transfers::{
    account, category, charge, dated, day, forecast_user, hold, month_of, months_of, move_between, moves, moves_in,
    plan_over, space_of,
};

const SALARY: i64 = 250_000;
const FREELANCE: i64 = 120_000;
const BENEFIT: i64 = 270_000;
const BUDGET: i64 = 60_000;
const SPENT_IN_DECEMBER: i64 = 5000;
const BALANCE: i64 = 75_200;

/// What the account received and what it moved on to savings over the three complete months.
const RECEIVED: i64 = 3 * SALARY + 2 * FREELANCE + 3 * BENEFIT;
const MOVED: i64 = 3 * (SALARY - BUDGET + BENEFIT) + 2 * FREELANCE;
const SHARE_PPM: i64 = MOVED * 1_000_000 / RECEIVED;

const MONTHS: [&str; 3] = ["2026-09", "2026-10", "2026-11"];

/// The part of an income landing in the account that is moved on.
fn swept(income: i64) -> i64 {
    share_of(income, SHARE_PPM)
}

fn swept_in_a_month() -> i64 {
    swept(SALARY + FREELANCE) + swept(BENEFIT)
}

struct World {
    user: User,
    business: Account,
    savings: Account,
    shared: Account,
    salary: Category,
    freelance: Category,
    benefit: Category,
}

impl World {
    /// Three months of history: the salary on the 28th, a client that pays two months out of three,
    /// and a benefit on the 30th. What came in on the 28th leaves on the 29th, less the month's
    /// business spend; the benefit leaves the day it lands.
    async fn new(app: &Application) -> laravel::Result<Self> {
        travel(app, "2026-12-09");
        let user = forecast_user().await?;
        let business = account(&user, "Business", AccountType::Checking, "2026-12-08", BALANCE).await?;
        let savings = account(&user, "Savings", AccountType::Savings, "2026-12-08", 1_500_000).await?;
        let shared = account(&user, "Shared savings", AccountType::Savings, "2026-12-08", 800_000).await?;
        let salary = category(&user, CategoryType::Income, "Salary").await?;
        let freelance = category(&user, CategoryType::Income, "Freelance").await?;
        let benefit = category(&user, CategoryType::Income, "Other income").await?;
        let company = category(&user, CategoryType::Expense, "Company").await?;

        for (month, invoiced) in MONTHS.into_iter().zip([true, false, true]) {
            let invoice = if invoiced { FREELANCE } else { 0 };
            charge(&business, &format!("{month}-28"), SALARY, Some(&salary)).await?;
            charge(&business, &format!("{month}-30"), BENEFIT, Some(&benefit)).await?;
            move_between(&business, &savings, &format!("{month}-29"), SALARY - BUDGET + invoice).await?;
            move_between(&business, &savings, &format!("{month}-30"), BENEFIT).await?;
            if invoiced {
                charge(&business, &format!("{month}-28"), FREELANCE, Some(&freelance)).await?;
            }
            for on in ["05", "15", "30"] {
                charge(&business, &format!("{month}-{on}"), -20_000, Some(&company)).await?;
            }
        }
        charge(&business, "2026-12-03", -SPENT_IN_DECEMBER, Some(&company)).await?;

        let budget = create!(Budget::factory().monthly() { user_id: user.id, period_start_day: Some(1) }).await?;
        budget.categories().sync(vec![company.id]).await?;
        for (from, to) in [("2026-11-01", "2026-11-30"), ("2026-12-01", "2026-12-31")] {
            create!(BudgetPeriod::factory() {
                budget_id: budget.id,
                start_date: day(from),
                end_date: day(to),
                allocated_amount: BUDGET,
            })
            .await?;
        }

        Ok(Self {
            user,
            business,
            savings,
            shared,
            salary,
            freelance,
            benefit,
        })
    }

    async fn checking(&self, balance: i64) -> laravel::Result<Account> {
        account(&self.user, "Daily", AccountType::Checking, "2026-12-08", balance).await
    }

    async fn plan(&self) -> laravel::Result<ForecastPlan> {
        plan_over(&self.user, 13).await
    }

    async fn page(&self, account: &str) -> laravel::Result<presenter::ForecastPage> {
        presenter::present(&self.user, space_of(&self.user), Some(account), 12, &[]).await
    }

    /// The estimate of what the account sends in January, the first whole month ahead.
    async fn january_from(&self, account: &Account) -> laravel::Result<TransferEstimate> {
        Ok(estimate(&self.plan().await?, "2027-01", |estimate| {
            estimate.from_account_id == account.id
        }))
    }

    async fn expects(&self, app: &Application, category: &Category, month: &str, amount: i64) {
        app.post("/forecast/estimates")
            .acting_as(&self.user)
            .json(json!({
                "account_id": self.business.id,
                "category_id": category.id,
                "month": month,
                "amount": amount,
                "scope": "from_here",
            }))
            .await
            .assert_redirect();
    }
}

fn travel(app: &Application, on: &str) {
    app.travel_to(format!("{on}T12:00:00Z").parse::<Timestamp>().expect("an instant"));
}

fn estimate(plan: &ForecastPlan, month: &str, is_it: impl Fn(&TransferEstimate) -> bool) -> TransferEstimate {
    plan.transfer_estimates
        .iter()
        .find(|estimate| estimate.month == month && is_it(estimate))
        .cloned()
        .expect("the estimate")
}

/// The share, the amount and the day of an estimate.
fn figures(estimate: &TransferEstimate) -> (Option<i64>, i64, String) {
    (estimate.income_share_ppm, estimate.amount, estimate.date.to_string())
}

fn level_of(plan: &ForecastPlan, account: &Account) -> (Option<app::enums::ForecastAlertLevel>, Vec<String>) {
    let alert = alerts::evaluate(&months_of(plan, account), Some(0));

    (alert.level, alert.soft_months)
}

#[laravel::test]
async fn learns_the_share_of_the_income_it_moves_on_from_the_three_months_before(
    app: Application,
) -> laravel::Result<()> {
    let world = World::new(&app).await?;

    let transfer = estimate(&world.plan().await?, "2026-12", |_| true);

    assert_eq!(
        (transfer.from_account_id, transfer.to_account_id),
        (world.business.id, world.savings.id)
    );
    assert_eq!(transfer.income_share_ppm, Some(SHARE_PPM));
    assert_eq!(transfer.planned, swept_in_a_month());

    Ok(())
}

#[laravel::test]
async fn moves_its_share_of_each_income_on_the_day_the_income_lands_never_before_it(
    app: Application,
) -> laravel::Result<()> {
    let world = World::new(&app).await?;

    let plan = world.plan().await?;

    assert_eq!(
        moves_in(&plan, &world.business, &world.savings, "2026-12"),
        dated(&[
            ("2026-12-28", swept(SALARY + FREELANCE)),
            ("2026-12-30", swept(BENEFIT)),
        ])
    );
    // February has no 30th: everything lands, and moves, on the 28th.
    assert_eq!(
        moves_in(&plan, &world.business, &world.savings, "2027-02"),
        dated(&[("2027-02-28", swept(SALARY + FREELANCE + BENEFIT))])
    );

    Ok(())
}

#[laravel::test]
async fn raises_no_alert_and_offers_no_transfer_for_the_account_the_income_passes_through(
    app: Application,
) -> laravel::Result<()> {
    let world = World::new(&app).await?;
    let plan = world.plan().await?;
    let pending = BUDGET - SPENT_IN_DECEMBER;
    let income = SALARY + FREELANCE + BENEFIT;

    let december = month_of(&plan, &world.business, "2026-12");

    assert_eq!(
        (december.income, december.expenses, december.transfers, december.close),
        (
            income,
            pending,
            -swept_in_a_month(),
            BALANCE + income - pending - swept_in_a_month()
        )
    );
    assert!(december.min > 0 && december.pessimistic_min > 0, "{december:?}");
    assert_eq!(level_of(&plan, &world.business), (None, Vec::new()));

    for view in [world.business.id.to_string(), presenter::ALL_ACCOUNTS.to_owned()] {
        let forecast = world.page(&view).await?.forecast;
        assert_eq!(forecast["alert"]["level"], "ok", "{view}");
        assert_eq!(forecast["alert"]["transfer"], Value::Null, "{view}");
        assert!(
            forecast["accounts"]
                .as_array()
                .expect("accounts")
                .iter()
                .all(|account| account["hasAlert"] == false),
            "{view}"
        );
    }

    Ok(())
}

#[laravel::test]
async fn sends_the_page_the_mark_and_the_definition_so_the_client_engine_draws_the_same_months_after_an_edit(
    app: Application,
) -> laravel::Result<()> {
    let world = World::new(&app).await?;

    let input = world
        .page(&world.business.id.to_string())
        .await?
        .projection_input
        .expect("an input");
    let estimated: Vec<&Value> = input["occurrences"]
        .as_array()
        .expect("occurrences")
        .iter()
        .filter(|occurrence| {
            occurrence["itemId"]
                .as_str()
                .is_some_and(|id| id.starts_with("transfer-estimate:"))
        })
        .collect();

    assert!(!estimated.is_empty());
    assert!(estimated.iter().all(|occurrence| occurrence["followsIncome"] == true));
    assert_eq!(
        input["followingTransfers"],
        json!([{
            "itemId": format!("transfer-estimate:{}:{}", world.business.id, world.savings.id),
            "accountId": world.business.id,
            "destinationAccountId": world.savings.id,
            "sharePpm": SHARE_PPM,
            "pending": 0,
        }])
    );

    Ok(())
}

#[laravel::test]
async fn shows_the_transfer_in_the_plan_with_what_it_will_move_each_month(app: Application) -> laravel::Result<()> {
    let world = World::new(&app).await?;

    let forecast = world.page(&world.business.id.to_string()).await?.forecast;
    let row = &forecast["plan"]["transfers"][0];

    assert_eq!(row["source"], "estimate");
    assert_eq!(row["direction"], "out");
    assert_eq!(row["counterpartyName"], "Savings");
    assert_eq!(row["amounts"]["2026-12"], -swept_in_a_month());
    assert_eq!(row["amounts"]["2027-01"], -swept_in_a_month());
    assert_eq!(
        row["current"],
        json!({ "planned": -swept_in_a_month(), "real": null, "date": "2026-12-28", "status": "pending" })
    );

    Ok(())
}

#[laravel::test]
async fn keeps_the_float_about_level_over_the_year_instead_of_piling_up_a_surplus_that_is_swept_in_real_life(
    app: Application,
) -> laravel::Result<()> {
    let world = World::new(&app).await?;

    let closes: Vec<i64> = months_of(&world.plan().await?, &world.business)
        .iter()
        .map(|month| month.close)
        .collect();
    let left_a_month = SALARY + FREELANCE + BENEFIT - swept_in_a_month() - BUDGET;

    assert_eq!(closes.len(), 13);
    assert_eq!(closes[0], BALANCE + left_a_month + SPENT_IN_DECEMBER);
    for pair in closes.windows(2) {
        assert!((pair[1] - pair[0] - left_a_month).abs() <= 1, "{closes:?}");
    }
    assert!(left_a_month < 5000);

    Ok(())
}

#[laravel::test]
async fn does_not_sweep_an_income_that_does_not_come(app: Application) -> laravel::Result<()> {
    let world = World::new(&app).await?;
    // The user says the benefit ends: nothing from January on.
    world.expects(&app, &world.benefit, "2027-01", 0).await;

    let plan = world.plan().await?;

    assert_eq!(
        moves_in(&plan, &world.business, &world.savings, "2027-01"),
        dated(&[("2027-01-28", swept(SALARY + FREELANCE))])
    );
    assert_eq!(estimate(&plan, "2027-01", |_| true).amount, swept(SALARY + FREELANCE));
    assert!(month_of(&plan, &world.business, "2027-01").min > 0);

    Ok(())
}

/// What the MCP's `get_forecast` answers from.
#[laravel::test]
async fn tells_get_forecast_the_same_no_strong_month_no_soft_month(app: Application) -> laravel::Result<()> {
    let world = World::new(&app).await?;

    let overview = presenter::overview(&world.user, space_of(&world.user), None, 12)
        .await?
        .expect("an overview");
    let context = overview.context.expect("a forecast");

    for account in &overview.accounts {
        let alert = &context.alerts[&account.id];
        assert_eq!((alert.level, alert.soft_months.len()), (None, 0), "{}", account.name);
    }
    let all = overview.all.expect("the total");
    assert_eq!(all["alert"]["level"], "ok");
    assert_eq!(all["alert"]["accountId"], Value::Null);
    assert_eq!(all["alert"]["transfer"], Value::Null);

    Ok(())
}

#[laravel::test]
async fn still_moves_on_the_first_day_the_income_that_landed_in_the_last_days_and_has_not_left_yet(
    app: Application,
) -> laravel::Result<()> {
    let world = World::new(&app).await?;
    let checking = world.checking(0).await?;
    // Paid on the 20th, moved on the 22nd. Today is the 21st: December's pay is in, and has not
    // left yet.
    for month in MONTHS {
        charge(&checking, &format!("{month}-20"), 100_000, Some(&world.salary)).await?;
        move_between(&checking, &world.shared, &format!("{month}-22"), 100_000).await?;
    }
    charge(&checking, "2026-12-20", 100_000, Some(&world.salary)).await?;
    hold(&checking, "2026-12-20", 110_000).await?;
    travel(&app, "2026-12-21");

    let plan = world.plan().await?;
    let december = estimate(&plan, "2026-12", |estimate| estimate.from_account_id == checking.id);

    assert_eq!(
        (december.income_share_ppm, december.income_pending, december.amount),
        (Some(1_000_000), 100_000, 100_000)
    );
    assert_eq!(
        moves_in(&plan, &checking, &world.shared, "2026-12"),
        dated(&[("2026-12-21", 100_000)])
    );
    assert_eq!(month_of(&plan, &checking, "2026-12").close, 10_000);

    Ok(())
}

/// A monthly line of the account, its payments matched by hand.
async fn salary_line(account: &Account, amount: i64, category: &Category) -> laravel::Result<ForecastItem> {
    create!(ForecastItem::factory().amount(amount) {
        user_id: account.user_id,
        account_id: account.id,
        space_id: account.space_id,
        name: "Salary",
        frequency: ForecastFrequency::Monthly,
        anchor_date: day("2026-01-25"),
        category_id: Some(category.id),
    })
    .await
}

async fn pay_line(
    line: &ForecastItem,
    account: &Account,
    paid: &str,
    due: &str,
    category: &Category,
) -> laravel::Result<()> {
    let payment = charge(account, paid, 100_000, Some(category)).await?;
    ForecastMatch::query()
        .filter(ForecastMatch::transaction_id.eq(payment.id))
        .delete()
        .await?;
    create!(ForecastMatch::factory() {
        forecast_item_id: line.id,
        transaction_id: payment.id,
        occurrence_date: day(due),
    })
    .await?;

    Ok(())
}

#[laravel::test]
async fn leaves_out_of_the_rest_of_the_month_card_what_followed_a_line_already_paid(
    app: Application,
) -> laravel::Result<()> {
    travel(&app, "2026-12-09");
    let user = forecast_user().await?;
    let salary = category(&user, CategoryType::Income, "Salary").await?;
    let checking = account(&user, "Daily", AccountType::Checking, "2026-12-08", 5000).await?;
    let side = account(&user, "Side", AccountType::Checking, "2026-12-08", 0).await?;
    create!(ForecastAccountSetting::factory() { account_id: side.id, included: false }).await?;
    let line = salary_line(&checking, 100_000, &salary).await?;
    // December's pay came early, on the 5th, and left the same day.
    for (paid, due) in [
        ("2026-09-25", "2026-09-25"),
        ("2026-10-25", "2026-10-25"),
        ("2026-11-25", "2026-11-25"),
        ("2026-12-05", "2026-12-25"),
    ] {
        pay_line(&line, &checking, paid, due, &salary).await?;
        move_between(&checking, &side, paid, 100_000).await?;
    }

    let plan = plan_over(&user, 1).await?;
    let card = rest_of_month::for_user(&user, space_of(&user)).await?.expect("a card");

    // The plan still holds the line's occurrence of the 25th and what follows it.
    assert_eq!(moves(&plan, &checking, &side), dated(&[("2026-12-25", 100_000)]));
    assert_eq!(card["lines"], json!([]));
    assert_eq!(card["endBalance"], 5000);

    Ok(())
}

#[laravel::test]
async fn moves_on_nothing_that_another_transfer_out_of_the_account_already_took(
    app: Application,
) -> laravel::Result<()> {
    let world = World::new(&app).await?;
    let checking = world.checking(0).await?;
    let fund = account(&world.user, "Fund", AccountType::Savings, "2026-12-08", 0).await?;
    // Half of each pay goes to one account and half to the other.
    for month in MONTHS {
        charge(&checking, &format!("{month}-20"), 100_000, Some(&world.salary)).await?;
        move_between(&checking, &world.shared, &format!("{month}-20"), 50_000).await?;
        move_between(&checking, &fund, &format!("{month}-21"), 50_000).await?;
    }
    // December's pay went whole to the first one.
    charge(&checking, "2026-12-20", 100_000, Some(&world.salary)).await?;
    move_between(&checking, &world.shared, "2026-12-20", 100_000).await?;
    hold(&checking, "2026-12-20", 0).await?;
    travel(&app, "2026-12-21");

    let plan = world.plan().await?;
    let mut pending: Vec<(String, i64)> = plan
        .input
        .following_transfers
        .iter()
        .filter(|transfer| transfer.account_id == checking.id.to_string())
        .map(|transfer| (transfer.destination_account_id.clone(), transfer.pending))
        .collect();
    pending.sort();
    let mut expected = vec![(world.shared.id.to_string(), 0), (fund.id.to_string(), 0)];
    expected.sort();

    assert_eq!(pending, expected);
    assert_eq!(month_of(&plan, &checking, "2026-12").min, 0);

    Ok(())
}

#[laravel::test]
async fn keeps_the_transfer_for_the_page_to_work_out_when_the_horizon_expects_no_income_at_all(
    app: Application,
) -> laravel::Result<()> {
    let world = World::new(&app).await?;
    for category in [&world.salary, &world.freelance, &world.benefit] {
        world.expects(&app, category, "2026-12", 0).await;
    }

    let plan = world.plan().await?;

    // Nothing to move, so no row; the definition stays, for an income the user adds.
    assert!(plan.transfer_estimates.is_empty());
    let ids: Vec<&str> = plan
        .input
        .following_transfers
        .iter()
        .map(|transfer| transfer.item_id.as_str())
        .collect();
    assert_eq!(
        ids,
        [format!("transfer-estimate:{}:{}", world.business.id, world.savings.id)]
    );

    Ok(())
}

#[laravel::test]
async fn projects_only_the_side_shown_when_the_account_the_income_lands_in_is_not_selected(
    app: Application,
) -> laravel::Result<()> {
    let world = World::new(&app).await?;

    let plan = plan::build(
        &world.user,
        space_of(&world.user),
        Some(&[world.savings.id]),
        13,
        world.user.local_today(),
    )
    .await?;

    // Its income is not in the input, so the occurrences stand on their own.
    assert!(plan.input.following_transfers.is_empty());
    assert_eq!(month_of(&plan, &world.savings, "2026-12").transfers, swept_in_a_month());

    Ok(())
}

/// A simulated income goes through the same schedule as a stored one, on every account it reaches.
#[laravel::test]
async fn a_simulated_income_is_moved_on_like_any_other(app: Application) -> laravel::Result<()> {
    let world = World::new(&app).await?;
    let simulated = app
        .post("/forecast/simulation")
        .acting_as(&world.user)
        .json(json!({
            "type": "income",
            "name": "Bonus",
            "account_id": world.business.id,
            "amount": 100_000,
            "date": "2027-01-15",
            "frequency": "once",
        }))
        .await;
    simulated.assert_redirect();
    let plan = world.plan().await?;
    let before = |account: &Account| month_of(&plan, account, "2027-01").close;

    let page = app
        .get(format!("/forecast?account={}", world.savings.id))
        .with_cookies_from(&simulated)
        .acting_as(&world.user)
        .header("x-inertia", "true")
        .await;
    page.assert_ok();
    let props = page.json()["props"].clone();

    let january = |months: &Value| -> Value {
        months
            .as_array()
            .expect("months")
            .iter()
            .find(|month| month["month"] == "2027-01")
            .cloned()
            .expect("January")
    };
    let changes: Vec<Value> = props["simulation"]["accounts"]
        .as_array()
        .expect("accounts")
        .iter()
        .map(|account| {
            let month = january(&account["months"]);
            json!([account["id"], account["role"], month["before"], month["after"]])
        })
        .collect();
    assert_eq!(
        changes,
        [
            json!([
                world.business.id,
                "from",
                before(&world.business),
                before(&world.business) + 100_000 - swept(100_000)
            ]),
            json!([
                world.savings.id,
                "to",
                before(&world.savings),
                before(&world.savings) + swept(100_000)
            ]),
        ]
    );
    assert_eq!(
        january(&props["simulation"]["baseline"])["close"],
        before(&world.savings)
    );
    assert_eq!(
        january(&props["forecast"]["projection"])["close"],
        before(&world.savings) + swept(100_000)
    );

    Ok(())
}

// ---------------------------------------------------------------------------------------------
// A transfer that does not follow income keeps its median, whole, on its usual day
// ---------------------------------------------------------------------------------------------

#[laravel::test]
async fn keeps_a_transfer_that_leaves_the_first_day_learnt_from_whose_income_an_earlier_one_had_already_moved(
    app: Application,
) -> laravel::Result<()> {
    let world = World::new(&app).await?;
    let checking = world.checking(50_000).await?;
    // August's pay left the day it came; the transfer of 1 September moved older money, in one of
    // the two months the pair moved anything.
    charge(&checking, "2026-08-31", 10_000, Some(&world.salary)).await?;
    move_between(&checking, &world.shared, "2026-08-31", 10_000).await?;
    move_between(&checking, &world.shared, "2026-09-01", 10_000).await?;
    charge(&checking, "2026-10-15", 10_000, Some(&world.salary)).await?;
    move_between(&checking, &world.shared, "2026-10-15", 10_000).await?;

    let january = world.january_from(&checking).await?;

    assert_eq!((january.income_share_ppm, january.amount), (None, 10_000));

    Ok(())
}

/// A pay of 1,000 on the 15th of each month and what moved to the shared account that day.
async fn paid_and_moved(world: &World, moved: [i64; 3]) -> laravel::Result<Account> {
    let checking = world.checking(50_000).await?;
    for (month, moved) in MONTHS.into_iter().zip(moved) {
        charge(&checking, &format!("{month}-15"), 100_000, Some(&world.salary)).await?;
        move_between(&checking, &world.shared, &format!("{month}-15"), moved).await?;
    }

    Ok(checking)
}

#[laravel::test]
async fn leaves_out_the_one_month_of_three_whose_transfer_took_more_than_had_come_in_as_the_median_does(
    app: Application,
) -> laravel::Result<()> {
    let world = World::new(&app).await?;
    // September's transfer moved 4,000 of older money on top of the pay.
    let checking = paid_and_moved(&world, [500_000, 100_000, 100_000]).await?;

    assert_eq!(
        figures(&world.january_from(&checking).await?),
        (Some(1_000_000), 100_000, "2027-01-15".to_owned())
    );

    Ok(())
}

#[laravel::test]
async fn keeps_a_pair_whole_when_two_of_its_three_months_took_more_than_had_come_in(
    app: Application,
) -> laravel::Result<()> {
    let world = World::new(&app).await?;
    let checking = paid_and_moved(&world, [101_000, 100_000, 102_000]).await?;

    assert_eq!(
        figures(&world.january_from(&checking).await?),
        (None, 101_000, "2027-01-15".to_owned())
    );

    Ok(())
}

#[laravel::test]
async fn projects_what_comes_back_as_a_transfer_of_its_own_so_the_account_keeps_the_net_of_the_two(
    app: Application,
) -> laravel::Result<()> {
    let world = World::new(&app).await?;
    let checking = world.checking(50_000).await?;
    // 1,000 goes on the day it is paid, and 900 of it comes back a few days later.
    for month in MONTHS {
        charge(&checking, &format!("{month}-10"), 100_000, Some(&world.salary)).await?;
        move_between(&checking, &world.shared, &format!("{month}-10"), 100_000).await?;
        move_between(&world.shared, &checking, &format!("{month}-15"), 90_000).await?;
    }

    let plan = world.plan().await?;
    let out = estimate(&plan, "2027-01", |estimate| estimate.from_account_id == checking.id);
    let back = estimate(&plan, "2027-01", |estimate| estimate.to_account_id == checking.id);
    let january = month_of(&plan, &checking, "2027-01");

    // Moving the 1,000 alone would close 900 a month short.
    assert_eq!(figures(&out), (Some(1_000_000), 100_000, "2027-01-10".to_owned()));
    assert_eq!(back.from_account_id, world.shared.id);
    assert_eq!(figures(&back), (None, 90_000, "2027-01-15".to_owned()));
    assert_eq!((january.income, january.transfers), (100_000, -10_000));
    assert_eq!(january.close, month_of(&plan, &checking, "2026-12").close + 90_000);

    Ok(())
}

/// January's estimates between the account and any other.
fn january_of(plan: &ForecastPlan, account: &Account) -> Vec<TransferEstimate> {
    plan.transfer_estimates
        .iter()
        .filter(|estimate| estimate.month == "2027-01" && estimate.touches(account.id))
        .cloned()
        .collect()
}

#[laravel::test]
async fn keeps_the_net_of_a_pair_one_way_of_which_follows_income_in_too_few_months_to_have_a_median_of_its_own(
    app: Application,
) -> laravel::Result<()> {
    let world = World::new(&app).await?;
    let checking = world.checking(500_000).await?;
    let second = account(&world.user, "Second", AccountType::Checking, "2026-12-08", 0).await?;
    // A standing order out each month; the other account is paid on the 20th, and once sent 900 of
    // its pay back.
    for (month, moved) in MONTHS.into_iter().zip([90_000, 100_000, 110_000]) {
        move_between(&checking, &second, &format!("{month}-05"), moved).await?;
        charge(&second, &format!("{month}-20"), 100_000, Some(&world.salary)).await?;
    }
    move_between(&second, &checking, "2026-11-20", 90_000).await?;

    let january = january_of(&world.plan().await?, &checking);

    // 900, 1,000 and 1,100 less the 900: the middle month nets 900.
    assert_eq!(january.len(), 1);
    assert_eq!(january[0].from_account_id, checking.id);
    assert_eq!(figures(&january[0]), (None, 90_000, "2027-01-05".to_owned()));

    Ok(())
}

#[laravel::test]
async fn reads_far_enough_back_for_a_transfer_from_before_the_months_to_take_its_own_income(
    app: Application,
) -> laravel::Result<()> {
    let world = World::new(&app).await?;
    let checking = world.checking(50_000).await?;
    // Two pays in August: the first left for another account on the 23rd, the second waited and left
    // with the 500 of 1 September.
    charge(&checking, "2026-08-21", 100_000, Some(&world.salary)).await?;
    charge(&checking, "2026-08-22", 100_000, Some(&world.salary)).await?;
    charge(&checking, "2026-09-01", 50_000, Some(&world.freelance)).await?;
    move_between(&checking, &world.savings, "2026-08-23", 100_000).await?;
    move_between(&checking, &world.shared, "2026-09-01", 150_000).await?;
    for (month, moved) in [("2026-10", 100_000), ("2026-11", 110_000)] {
        charge(&checking, &format!("{month}-15"), 100_000, Some(&world.salary)).await?;
        move_between(&checking, &world.shared, &format!("{month}-15"), moved).await?;
    }

    let january = world.january_from(&checking).await?;

    assert_eq!(january.to_account_id, world.shared.id);
    assert_eq!(january.income_share_ppm, Some(1_000_000));

    Ok(())
}

#[laravel::test]
async fn keeps_the_net_of_a_pair_whose_money_also_comes_back_when_neither_way_follows_income(
    app: Application,
) -> laravel::Result<()> {
    let world = World::new(&app).await?;
    let checking = world.checking(100_000).await?;
    // A standing order on the 10th, before the pay of the 25th, and 200 of it back on the 15th.
    for month in MONTHS {
        charge(&checking, &format!("{month}-25"), 200_000, Some(&world.salary)).await?;
        move_between(&checking, &world.shared, &format!("{month}-10"), 50_000).await?;
        move_between(&world.shared, &checking, &format!("{month}-15"), 20_000).await?;
    }

    let january = january_of(&world.plan().await?, &checking);

    assert_eq!(january.len(), 1);
    assert_eq!(january[0].from_account_id, checking.id);
    assert_eq!(figures(&january[0]), (None, 30_000, "2027-01-10".to_owned()));

    Ok(())
}

#[laravel::test]
async fn keeps_a_standing_order_that_leaves_before_the_salary_on_its_usual_day_whole(
    app: Application,
) -> laravel::Result<()> {
    let world = World::new(&app).await?;
    let checking = world.checking(100_000).await?;
    for month in MONTHS {
        charge(&checking, &format!("{month}-25"), 200_000, Some(&world.salary)).await?;
        move_between(&checking, &world.shared, &format!("{month}-10"), 50_000).await?;
    }

    let plan = world.plan().await?;

    assert_eq!(
        figures(&world.january_from(&checking).await?),
        (None, 50_000, "2027-01-10".to_owned())
    );
    assert_eq!(
        moves_in(&plan, &checking, &world.shared, "2027-01"),
        dated(&[("2027-01-10", 50_000)])
    );

    Ok(())
}

#[laravel::test]
async fn keeps_a_transfer_that_takes_a_little_more_than_the_income_whole_so_the_shortfall_it_causes_still_shows(
    app: Application,
) -> laravel::Result<()> {
    // The second time, later income of the month would make up for the difference.
    for makes_up in [false, true] {
        let world = World::new(&app).await?;
        let checking = world.checking(5000).await?;
        for month in MONTHS {
            charge(&checking, &format!("{month}-20"), 100_000, Some(&world.salary)).await?;
            move_between(&checking, &world.shared, &format!("{month}-21"), 110_000).await?;
            if makes_up {
                charge(&checking, &format!("{month}-28"), 10_000, Some(&world.freelance)).await?;
            }
        }

        assert_eq!(
            figures(&world.january_from(&checking).await?),
            (None, 110_000, "2027-01-21".to_owned())
        );
        assert!(month_of(&world.plan().await?, &checking, "2027-01").min < 0);
    }

    Ok(())
}

#[laravel::test]
async fn learns_the_share_from_the_complete_months_only_whatever_the_month_in_progress_brought(
    app: Application,
) -> laravel::Result<()> {
    let world = World::new(&app).await?;
    let checking = paid_and_moved(&world, [100_000; 3]).await?;
    // A one-off 10,000 this month that stayed in the account.
    charge(&checking, "2026-12-02", 1_000_000, Some(&world.freelance)).await?;

    assert_eq!(
        figures(&world.january_from(&checking).await?),
        (Some(1_000_000), 100_000, "2027-01-15".to_owned())
    );

    Ok(())
}

#[laravel::test]
async fn counts_the_income_of_the_last_day_of_a_month_for_the_transfer_that_moved_it_on_the_first_of_the_next(
    app: Application,
) -> laravel::Result<()> {
    let world = World::new(&app).await?;
    let checking = world.checking(10_000).await?;
    for (paid, moved) in [
        ("2026-08-31", "2026-09-01"),
        ("2026-09-30", "2026-10-01"),
        ("2026-10-31", "2026-11-01"),
        ("2026-11-30", "2026-12-01"),
    ] {
        charge(&checking, paid, 100_000, Some(&world.salary)).await?;
        move_between(&checking, &world.shared, moved, 100_000).await?;
    }

    let january = world.january_from(&checking).await?;

    assert_eq!((january.income_share_ppm, january.amount), (Some(1_000_000), 100_000));

    Ok(())
}

#[laravel::test]
async fn keeps_a_transfer_that_moves_more_than_the_income_that_landed_before_it(
    app: Application,
) -> laravel::Result<()> {
    let world = World::new(&app).await?;
    let checking = world.checking(900_000).await?;
    for month in MONTHS {
        charge(&checking, &format!("{month}-14"), 50_000, Some(&world.freelance)).await?;
        move_between(&checking, &world.shared, &format!("{month}-15"), 300_000).await?;
    }

    assert_eq!(
        figures(&world.january_from(&checking).await?),
        (None, 300_000, "2027-01-15".to_owned())
    );

    Ok(())
}

#[laravel::test]
async fn keeps_a_transfer_out_of_an_account_the_forecast_leaves_out_which_has_no_projected_income_to_move_with(
    app: Application,
) -> laravel::Result<()> {
    let world = World::new(&app).await?;
    let payroll = account(&world.user, "Payroll", AccountType::Checking, "2026-12-08", 0).await?;
    let daily = world.checking(100_000).await?;
    create!(ForecastAccountSetting::factory() { account_id: payroll.id, included: false }).await?;
    for month in MONTHS {
        charge(&payroll, &format!("{month}-25"), 200_000, Some(&world.salary)).await?;
        move_between(&payroll, &daily, &format!("{month}-25"), 200_000).await?;
    }

    assert_eq!(
        figures(&world.january_from(&payroll).await?),
        (None, 200_000, "2027-01-25".to_owned())
    );
    assert_eq!(month_of(&world.plan().await?, &daily, "2027-01").transfers, 200_000);

    Ok(())
}

#[laravel::test]
async fn follows_income_that_paid_a_line_the_user_made_which_the_estimates_leave_out(
    app: Application,
) -> laravel::Result<()> {
    let world = World::new(&app).await?;
    let checking = world.checking(100_000).await?;
    let line = salary_line(&checking, 100_000, &world.salary).await?;
    for month in MONTHS {
        let paid = format!("{month}-25");
        pay_line(&line, &checking, &paid, &paid, &world.salary).await?;
        move_between(&checking, &world.shared, &format!("{month}-26"), 75_000).await?;
    }

    // The line lands on the 25th, so the transfer moves that day.
    assert_eq!(
        figures(&world.january_from(&checking).await?),
        (Some(750_000), 75_000, "2027-01-25".to_owned())
    );

    Ok(())
}

#[laravel::test]
async fn keeps_a_card_payment_whole_even_when_it_is_charged_right_after_the_salary(
    app: Application,
) -> laravel::Result<()> {
    let world = World::new(&app).await?;
    let checking = world.checking(100_000).await?;
    let card = account(&world.user, "Card", AccountType::CreditCard, "2026-12-08", 0).await?;
    for month in MONTHS {
        charge(&checking, &format!("{month}-25"), 200_000, Some(&world.salary)).await?;
        move_between(&checking, &card, &format!("{month}-26"), 90_000).await?;
    }

    assert_eq!(
        figures(&world.january_from(&checking).await?),
        (None, 90_000, "2027-01-26".to_owned())
    );

    Ok(())
}

// ---------------------------------------------------------------------------------------------
// An account that moves its income on and gets a monthly budget back
// ---------------------------------------------------------------------------------------------

/// Each income is moved on to savings, now the day it lands, now a week later with the next one,
/// once with a little more than had come in; and on the last days of the month savings sends back
/// what the next month may spend.
async fn daily_with_a_budget_back(world: &World) -> laravel::Result<Account> {
    let daily = world.checking(60_000).await?;
    let food = category(&world.user, CategoryType::Expense, "Food").await?;
    for month in MONTHS {
        charge(&daily, &format!("{month}-23"), 300_000, Some(&world.salary)).await?;
        charge(&daily, &format!("{month}-30"), 260_000, Some(&world.benefit)).await?;
        for on in ["05", "15", "25"] {
            charge(&daily, &format!("{month}-{on}"), -12_000, Some(&food)).await?;
        }
    }
    charge(&daily, "2026-12-03", -10_000, Some(&food)).await?;

    // September: each income leaves the day it lands, the second with 90 more.
    move_between(&daily, &world.shared, "2026-09-23", 300_000).await?;
    move_between(&daily, &world.shared, "2026-09-30", 269_000).await?;
    move_between(&world.shared, &daily, "2026-09-30", 40_000).await?;
    // October: the pay waits a week and leaves with the benefit.
    move_between(&daily, &world.shared, "2026-10-30", 560_000).await?;
    move_between(&world.shared, &daily, "2026-10-31", 250_000).await?;
    // November: each the day it lands.
    move_between(&daily, &world.shared, "2026-11-23", 300_000).await?;
    move_between(&daily, &world.shared, "2026-11-30", 260_000).await?;
    move_between(&world.shared, &daily, "2026-11-30", 38_000).await?;

    Ok(daily)
}

#[laravel::test]
async fn follows_the_income_one_way_and_brings_the_budget_back_the_other_each_on_its_own_row(
    app: Application,
) -> laravel::Result<()> {
    let world = World::new(&app).await?;
    let daily = daily_with_a_budget_back(&world).await?;

    let plan = world.plan().await?;
    let out = estimate(&plan, "2026-12", |estimate| estimate.from_account_id == daily.id);
    let back = estimate(&plan, "2026-12", |estimate| estimate.to_account_id == daily.id);

    // Every pay and benefit went on, the 90 of older money apart; of what came back, 400 is the
    // middle month.
    assert_eq!(
        (out.to_account_id, back.from_account_id),
        (world.shared.id, world.shared.id)
    );
    assert_eq!((out.income_share_ppm, out.amount), (Some(1_000_000), 560_000));
    assert_eq!(figures(&back), (None, 40_000, "2026-12-30".to_owned()));

    let forecast = world.page(&daily.id.to_string()).await?.forecast;
    let mut rows: Vec<Value> = forecast["plan"]["transfers"]
        .as_array()
        .expect("transfers")
        .iter()
        .map(|row| json!([row["direction"], row["amounts"]["2026-12"], row["amounts"]["2027-01"]]))
        .collect();
    rows.sort_by_key(Value::to_string);
    assert_eq!(
        rows,
        [json!(["in", 40_000, 40_000]), json!(["out", -560_000, -560_000])]
    );

    Ok(())
}

#[laravel::test]
async fn draws_no_shortfall_in_the_month_in_progress(app: Application) -> laravel::Result<()> {
    let world = World::new(&app).await?;
    let daily = daily_with_a_budget_back(&world).await?;

    let plan = world.plan().await?;
    let december = month_of(&plan, &daily, "2026-12");

    assert_eq!(
        moves_in(&plan, &daily, &world.shared, "2026-12"),
        dated(&[("2026-12-23", 300_000), ("2026-12-30", 260_000)])
    );
    assert_eq!(
        moves_in(&plan, &world.shared, &daily, "2026-12"),
        dated(&[("2026-12-30", 40_000)])
    );
    // 600.00 to start with, less the 260.00 still to spend, until the 400.00 come back.
    assert_eq!(
        (
            december.income,
            december.expenses,
            december.transfers,
            december.min,
            december.close
        ),
        (560_000, 26_000, -520_000, 34_000, 74_000)
    );
    assert!(december.pessimistic_min > 0);
    assert_eq!(level_of(&plan, &daily), (None, Vec::new()));

    Ok(())
}
