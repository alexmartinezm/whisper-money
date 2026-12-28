//! The user's own word on the usual transfers between their accounts: stopped, another figure or
//! other accounts, for one month or from it on, and back to what the history says. Without it, a
//! transfer the user stopped, or now makes from another account, kept being projected for the three
//! months its history takes to forget it.
//!
//! The clock is fixed on 10 Dec 2026.

use std::sync::Arc;
use std::sync::atomic::{AtomicBool, Ordering};

use app::enums::{AccountType, CategoryType};
use app::models::{
    Account, ForecastAccountSetting, ForecastAlert, ForecastItem, ForecastTransferAdjustment, Space, User,
};
use app::services::forecast::plan::ForecastPlan;
use app::services::forecast::projector::{ProjectedMonth, project};
use app::services::forecast::transfers::TransferEstimate;
use app::services::forecast::{alert_service, presenter, start_over};
use laravel::model::{create, update};
use laravel::str::Uuid;
use laravel::testing::TestResponse;
use laravel::testing::prelude::*;
use laravel::time::Timestamp;
use serde_json::{Value, json};

use crate::support::forecast_transfers::{
    account, category, charge, dated, day, forecast_user, month_of, months_of, move_between, moves, moves_in,
    plan_over, space_of,
};

const SHOWN: [&str; 4] = ["2026-12", "2027-01", "2027-02", "2027-03"];

fn body(from: &Account, to: &Account, data: &Value) -> Value {
    let mut body = json!({
        "from_account_id": from.id,
        "to_account_id": to.id,
        "month": "2026-12",
        "scope": "from_here",
    });
    body.as_object_mut()
        .expect("an object")
        .extend(data.as_object().expect("an object").clone());

    body
}

async fn adjust(app: &Application, user: &User, from: &Account, to: &Account, data: Value) -> TestResponse {
    app.post("/forecast/transfers")
        .acting_as(user)
        .json(body(from, to, &data))
        .await
}

async fn adjusted(app: &Application, user: &User, from: &Account, to: &Account, data: Value) {
    adjust(app, user, from, to, data).await.assert_redirect();
}

async fn undo(app: &Application, user: &User, from: &Account, to: &Account, month: &str) -> TestResponse {
    app.delete("/forecast/transfers")
        .acting_as(user)
        .json(body(from, to, &json!({ "month": month })))
        .await
}

async fn page(user: &User, account: &Account) -> laravel::Result<presenter::ForecastPage> {
    presenter::present(user, space_of(user), Some(&account.id.to_string()), 3, &[]).await
}

async fn stored() -> laravel::Result<Vec<ForecastTransferAdjustment>> {
    ForecastTransferAdjustment::query()
        .order_by(ForecastTransferAdjustment::starts_on)
        .order_by(ForecastTransferAdjustment::amount)
        .get()
        .await
}

async fn only_one_stored() -> laravel::Result<ForecastTransferAdjustment> {
    let mut stored = stored().await?;
    assert_eq!(stored.len(), 1);

    Ok(stored.remove(0))
}

fn days(moves: Vec<(String, i64)>) -> Vec<String> {
    moves.into_iter().map(|(date, _)| date).collect()
}

fn mins(months: &Value) -> Vec<i64> {
    months
        .as_array()
        .expect("months")
        .iter()
        .map(|month| month["min"].as_i64().expect("a minimum"))
        .collect()
}

fn december(plan: &ForecastPlan) -> Vec<&TransferEstimate> {
    plan.transfer_estimates
        .iter()
        .filter(|estimate| estimate.month == "2026-12")
        .collect()
}

fn travel(app: &Application, to: &str) {
    app.travel_to(to.parse::<Timestamp>().expect("an instant"));
}

// ---------------------------------------------------------------------------------------------
// A usual transfer the user stopped
// ---------------------------------------------------------------------------------------------

/// A contribution of 200 on the 18th of each month, from a broker's cash account that holds 30.00
/// to an index fund, which the user has stopped for good.
struct Contribution {
    user: User,
    cash: Account,
    fund: Account,
    daily: Account,
}

async fn contribution(app: &Application) -> laravel::Result<Contribution> {
    travel(app, "2026-12-10T12:00:00Z");
    let user = forecast_user().await?;
    let cash = account(&user, "Broker cash", AccountType::Savings, "2026-12-09", 3000).await?;
    let fund = account(&user, "Index fund", AccountType::Investment, "2026-12-09", 2_000_000).await?;
    let daily = account(&user, "Daily", AccountType::Checking, "2026-12-09", 500_000).await?;
    for on in ["2026-09-18", "2026-10-18", "2026-11-19"] {
        move_between(&cash, &fund, on, 20_000).await?;
    }

    Ok(Contribution {
        user,
        cash,
        fund,
        daily,
    })
}

impl Contribution {
    async fn adjusted(&self, app: &Application, data: Value) {
        adjusted(app, &self.user, &self.cash, &self.fund, data).await;
    }

    async fn plan(&self) -> laravel::Result<ForecastPlan> {
        plan_over(&self.user, 4).await
    }

    async fn moves(&self) -> laravel::Result<Vec<(String, i64)>> {
        Ok(moves(&self.plan().await?, &self.cash, &self.fund))
    }

    async fn other_fund(&self) -> laravel::Result<Account> {
        account(&self.user, "Other fund", AccountType::Investment, "2026-12-09", 0).await
    }

    /// A second routine out of the same account, 300 on the 11th, still to come this month.
    async fn pension(&self) -> laravel::Result<Account> {
        let pension = account(&self.user, "Pension", AccountType::Retirement, "2026-12-09", 0).await?;
        for on in ["2026-09-11", "2026-10-11", "2026-11-11"] {
            move_between(&self.cash, &pension, on, 30_000).await?;
        }

        Ok(pension)
    }
}

#[laravel::test]
async fn warns_about_a_contribution_that_will_not_happen_and_offers_a_transfer_to_cover_it_while_nothing_says_it_stopped(
    app: Application,
) -> laravel::Result<()> {
    let world = contribution(&app).await?;

    let forecast = page(&world.user, &world.cash).await?.forecast;

    // -170.00 on 18 Dec, and 200 lower each month: the warning names the lowest month, the transfer
    // covers it from the first.
    assert_eq!(forecast["projection"][0]["min"], 3000 - 20_000);
    assert_eq!(forecast["projection"][0]["minDate"], "2026-12-18");
    assert_eq!(forecast["alert"]["level"], "strong");
    assert_eq!(forecast["alert"]["month"], "2027-03");
    assert_eq!(forecast["alert"]["min"], 3000 - 4 * 20_000);
    assert_eq!(forecast["alert"]["transfer"]["fromAccountId"], json!(world.daily.id));
    assert_eq!(forecast["alert"]["transfer"]["amount"], 80_000);
    assert_eq!(forecast["alert"]["transfer"]["month"], "2026-12");
    // A transfer the user never touched and that follows no income says nothing more than its row.
    assert_eq!(forecast["plan"]["transfers"][0].get("transfer"), None);

    Ok(())
}

#[laravel::test]
async fn drops_the_warning_and_the_suggested_transfer_once_the_user_stops_it_from_december_on(
    app: Application,
) -> laravel::Result<()> {
    let world = contribution(&app).await?;

    world.adjusted(&app, json!({ "amount": 0 })).await;

    let forecast = page(&world.user, &world.cash).await?.forecast;
    let row = &forecast["plan"]["transfers"][0];
    assert_eq!(forecast["alert"]["level"], "ok");
    assert_eq!(forecast["alert"]["transfer"], Value::Null);
    assert_eq!(mins(&forecast["projection"]), [3000; 4]);
    assert!(world.moves().await?.is_empty());
    // The row stays, so the user can put it back.
    assert_eq!(
        row["id"],
        format!("transfer-estimate:{}:{}", world.cash.id, world.fund.id)
    );
    assert_eq!(
        row["amounts"],
        json!({ "2026-12": 0, "2027-01": 0, "2027-02": 0, "2027-03": 0 })
    );
    assert_eq!(
        row["transfer"],
        json!({
            "fromAccountId": world.cash.id,
            "toAccountId": world.fund.id,
            "followsIncome": false,
            "adjustedMonths": SHOWN,
            "stoppedMonths": SHOWN,
        })
    );
    let stored = only_one_stored().await?;
    assert_eq!((stored.starts_on, stored.ends_on), (day("2026-12-01"), None));
    assert_eq!(stored.amount, Some(0));
    assert_eq!(stored.space_id, world.user.current_space_id);

    Ok(())
}

#[laravel::test]
async fn stops_it_for_one_month_only_and_the_month_after_moves_again(app: Application) -> laravel::Result<()> {
    let world = contribution(&app).await?;

    world.adjusted(&app, json!({ "amount": 0, "scope": "month" })).await;

    let forecast = page(&world.user, &world.cash).await?.forecast;
    assert_eq!(forecast["alert"]["min"], 3000 - 3 * 20_000);
    assert_eq!(
        mins(&forecast["projection"]),
        [3000, 3000 - 20_000, 3000 - 2 * 20_000, 3000 - 3 * 20_000]
    );
    assert_eq!(days(world.moves().await?), ["2027-01-18", "2027-02-18", "2027-03-18"]);
    let transfer = &forecast["plan"]["transfers"][0]["transfer"];
    assert_eq!(transfer["adjustedMonths"], json!(["2026-12"]));
    assert_eq!(transfer["stoppedMonths"], json!(["2026-12"]));
    assert_eq!(only_one_stored().await?.ends_on, Some(day("2026-12-31")));

    Ok(())
}

#[laravel::test]
async fn goes_back_to_the_estimate_from_a_month_on_and_to_the_whole_of_it_from_the_first_one(
    app: Application,
) -> laravel::Result<()> {
    let world = contribution(&app).await?;
    world.adjusted(&app, json!({ "amount": 0 })).await;

    undo(&app, &world.user, &world.cash, &world.fund, "2027-02")
        .await
        .assert_redirect();

    assert_eq!(only_one_stored().await?.ends_on, Some(day("2027-01-31")));
    assert_eq!(days(world.moves().await?), ["2027-02-18", "2027-03-18"]);

    undo(&app, &world.user, &world.cash, &world.fund, "2026-12")
        .await
        .assert_redirect();

    assert!(stored().await?.is_empty());
    let alert = page(&world.user, &world.cash).await?.forecast["alert"].clone();
    assert_eq!(
        (&alert["level"], &alert["min"]),
        (&json!("strong"), &json!(3000 - 4 * 20_000))
    );

    Ok(())
}

#[laravel::test]
async fn takes_another_figure_for_one_month_or_from_it_on_the_later_start_counting_where_both_cover(
    app: Application,
) -> laravel::Result<()> {
    let world = contribution(&app).await?;
    world.adjusted(&app, json!({ "amount": 100 })).await;
    world
        .adjusted(&app, json!({ "amount": 50, "month": "2027-02", "scope": "month" }))
        .await;

    let forecast = page(&world.user, &world.cash).await?.forecast;
    assert_eq!(
        world.moves().await?,
        dated(&[
            ("2026-12-18", 100),
            ("2027-01-18", 100),
            ("2027-02-18", 50),
            ("2027-03-18", 100),
        ])
    );
    assert_eq!(forecast["alert"]["level"], "ok");
    let transfer = &forecast["plan"]["transfers"][0]["transfer"];
    assert_eq!(transfer["adjustedMonths"], json!(SHOWN));
    assert_eq!(transfer["stoppedMonths"], json!([]));

    // From January on replaces what started later, February's one month too.
    world.adjusted(&app, json!({ "amount": 70, "month": "2027-01" })).await;

    assert_eq!(
        world.moves().await?,
        dated(&[
            ("2026-12-18", 100),
            ("2027-01-18", 70),
            ("2027-02-18", 70),
            ("2027-03-18", 70),
        ])
    );
    assert_eq!(stored().await?.len(), 2);

    Ok(())
}

#[laravel::test]
async fn leaves_to_move_in_the_month_in_progress_only_what_the_figure_has_left_after_what_already_went(
    app: Application,
) -> laravel::Result<()> {
    let world = contribution(&app).await?;
    move_between(&world.cash, &world.fund, "2026-12-05", 6000).await?;
    world
        .adjusted(&app, json!({ "amount": 10_000, "scope": "month" }))
        .await;

    let plan = world.plan().await?;
    let estimate = december(&plan)[0];
    assert_eq!(
        (estimate.planned, estimate.moved, estimate.amount),
        (10_000, 6000, 4000)
    );
    assert!(estimate.adjusted && !estimate.stopped);

    // Stopped, what already went stays and nothing more leaves.
    world.adjusted(&app, json!({ "amount": 0, "scope": "month" })).await;

    let plan = world.plan().await?;
    let estimate = december(&plan)[0];
    assert_eq!((estimate.planned, estimate.moved, estimate.amount), (0, 6000, 0));
    assert!(estimate.stopped);
    assert!(estimate.to_occurrences().is_empty());

    Ok(())
}

#[laravel::test]
async fn resolves_the_stored_alert_once_the_transfer_is_stopped(app: Application) -> laravel::Result<()> {
    let world = contribution(&app).await?;
    // The hourly run only looks at a user who planned something.
    create!(ForecastItem::factory().amount(-1000) {
        user_id: world.user.id,
        account_id: world.daily.id,
        anchor_date: day("2026-01-15"),
    })
    .await?;
    let open = || {
        ForecastAlert::query()
            .filter(ForecastAlert::account_id.eq(world.cash.id) & ForecastAlert::resolved_at.is_null())
            .count()
    };
    alert_service::refresh(&world.user).await?;
    assert!(open().await? > 0);

    world.adjusted(&app, json!({ "amount": 0 })).await;
    alert_service::refresh(&world.user).await?;

    assert_eq!(open().await?, 0);

    Ok(())
}

#[laravel::test]
async fn moves_it_to_another_account_from_a_month_on_keeping_its_day_and_its_figure(
    app: Application,
) -> laravel::Result<()> {
    let world = contribution(&app).await?;
    let other = world.other_fund().await?;
    world
        .adjusted(
            &app,
            json!({
                "amount": null,
                "month": "2027-02",
                "new_from_account_id": world.cash.id,
                "new_to_account_id": other.id,
            }),
        )
        .await;

    let plan = world.plan().await?;
    let forecast = page(&world.user, &world.cash).await?.forecast;
    let rows = forecast["plan"]["transfers"].as_array().expect("rows");
    let learnt = format!("transfer-estimate:{}:{}", world.cash.id, world.fund.id);
    let moved = format!(
        "transfer-estimate:{}:{}:{}:{}",
        world.cash.id, other.id, world.cash.id, world.fund.id
    );

    assert_eq!(
        moves(&plan, &world.cash, &world.fund),
        dated(&[("2026-12-18", 20_000), ("2027-01-18", 20_000)])
    );
    assert_eq!(
        moves(&plan, &world.cash, &other),
        dated(&[("2027-02-18", 20_000), ("2027-03-18", 20_000)])
    );
    // Two rows: the pair it was learnt on until January, the accounts it moves between after.
    assert_eq!(rows.len(), 2);
    assert!(rows.iter().any(|row| row["id"] == learnt));
    let row = rows.iter().find(|row| row["id"] == moved).expect("the moved row");
    assert_eq!(row["name"], "Other fund");
    assert_eq!(row["amounts"], json!({ "2027-02": -20_000, "2027-03": -20_000 }));
    assert_eq!(row["definition"]["accountId"], json!(world.cash.id));
    assert_eq!(row["definition"]["destinationAccountId"], json!(other.id));
    // Its adjustments stay under the pair the history is on.
    assert_eq!(row["transfer"]["fromAccountId"], json!(world.cash.id));
    assert_eq!(row["transfer"]["toAccountId"], json!(world.fund.id));
    assert_eq!(row["transfer"]["adjustedMonths"], json!(["2027-02", "2027-03"]));
    assert_eq!(plan.occurrence_names()[&moved], "Broker cash → Other fund");

    Ok(())
}

#[laravel::test]
async fn keeps_a_figure_and_the_accounts_apart_stopping_one_month_leaves_where_it_goes_alone(
    app: Application,
) -> laravel::Result<()> {
    let world = contribution(&app).await?;
    let other = world.other_fund().await?;
    world
        .adjusted(
            &app,
            json!({ "new_from_account_id": world.cash.id, "new_to_account_id": other.id }),
        )
        .await;
    world
        .adjusted(&app, json!({ "amount": 0, "month": "2027-01", "scope": "month" }))
        .await;

    assert_eq!(
        days(moves(&world.plan().await?, &world.cash, &other)),
        ["2026-12-18", "2027-02-18", "2027-03-18"]
    );

    // Back to the estimate's figure, the accounts kept; then all of it.
    world.adjusted(&app, json!({ "amount": 0 })).await;
    world.adjusted(&app, json!({ "estimate": true })).await;

    assert_eq!(
        days(moves(&world.plan().await?, &world.cash, &other)),
        ["2026-12-18", "2027-01-18", "2027-02-18", "2027-03-18"]
    );
    assert_eq!(only_one_stored().await?.new_to_account_id, Some(other.id));

    // The pair it was learnt on puts it back where the history has it.
    world
        .adjusted(
            &app,
            json!({ "new_from_account_id": world.cash.id, "new_to_account_id": world.fund.id }),
        )
        .await;

    assert!(stored().await?.is_empty());

    Ok(())
}

#[laravel::test]
async fn counts_in_the_month_in_progress_what_already_went_between_the_accounts_it_was_moved_to(
    app: Application,
) -> laravel::Result<()> {
    let world = contribution(&app).await?;
    let other = world.other_fund().await?;
    // The user already made December's contribution to the new fund.
    move_between(&world.cash, &other, "2026-12-04", 20_000).await?;
    world.adjusted(&app, json!({ "new_to_account_id": other.id })).await;

    let plan = world.plan().await?;

    assert_eq!((december(&plan)[0].moved, december(&plan)[0].amount), (20_000, 0));
    assert_eq!(
        days(moves(&plan, &world.cash, &other)),
        ["2027-01-18", "2027-02-18", "2027-03-18"]
    );

    Ok(())
}

#[laravel::test]
async fn tells_the_page_what_went_between_two_accounts_this_month_that_no_usual_transfer_counts(
    app: Application,
) -> laravel::Result<()> {
    let world = contribution(&app).await?;
    let other = world.other_fund().await?;
    // Older than the three months, so one transfer in November is not yet a usual one.
    charge(&other, "2026-08-01", -100, None).await?;
    move_between(&world.cash, &other, "2026-11-28", 9000).await?;
    move_between(&world.cash, &other, "2026-12-04", 30_000).await?;
    move_between(&world.cash, &world.fund, "2026-12-05", 6000).await?;
    let uncounted = async || {
        app.get("/forecast")
            .acting_as(&world.user)
            .await
            .assert_ok()
            .assert_inertia()
            .prop("uncountedMoves")
            .cloned()
    };
    let left =
        |amount: i64| Some(json!([{ "fromAccountId": world.cash.id, "toAccountId": other.id, "amount": amount }]));

    assert_eq!(uncounted().await, left(30_000));

    world.adjusted(&app, json!({ "new_to_account_id": other.id })).await;

    // 60 had gone to the old fund: 140 of the 200 were left for the payment to cover.
    assert_eq!(uncounted().await, left(16_000));
    let forecast = page(&world.user, &world.cash).await?.forecast;
    let row = &forecast["plan"]["transfers"][0];
    assert_eq!(row["current"]["real"], -20_000);
    assert_eq!(row["transfer"]["countedAfterMove"], 14_000);

    Ok(())
}

#[laravel::test]
async fn counts_a_payment_between_the_new_accounts_once_when_two_transfers_were_moved_to_them(
    app: Application,
) -> laravel::Result<()> {
    let world = contribution(&app).await?;
    let other = world.other_fund().await?;
    let pension = world.pension().await?;
    // One payment of 200 to the new fund, then both routines are moved there.
    move_between(&world.cash, &other, "2026-12-04", 20_000).await?;
    world.adjusted(&app, json!({ "new_to_account_id": other.id })).await;
    adjusted(
        &app,
        &world.user,
        &world.cash,
        &pension,
        json!({ "new_to_account_id": other.id }),
    )
    .await;

    let plan = world.plan().await?;
    let december = december(&plan);

    // The 200 pay one of them, not both: 300 are still to move.
    assert_eq!(december.iter().map(|estimate| estimate.moved).sum::<i64>(), 20_000);
    assert_eq!(december.iter().map(|estimate| estimate.amount).sum::<i64>(), 30_000);
    let left: i64 = moves_in(&plan, &world.cash, &other, "2026-12")
        .iter()
        .map(|(_, amount)| amount)
        .sum();
    assert_eq!(left, 30_000);

    Ok(())
}

#[laravel::test]
async fn takes_either_side_of_the_accounts_on_its_own_the_other_staying_as_it_is_in_force(
    app: Application,
) -> laravel::Result<()> {
    let world = contribution(&app).await?;
    let other = world.other_fund().await?;
    // As from a sheet opened before the first edit: each names only the side it changed.
    world.adjusted(&app, json!({ "new_to_account_id": other.id })).await;
    world
        .adjusted(
            &app,
            json!({ "month": "2027-01", "new_from_account_id": world.daily.id }),
        )
        .await;

    let plan = world.plan().await?;

    assert_eq!(days(moves(&plan, &world.cash, &other)), ["2026-12-18"]);
    assert_eq!(
        days(moves(&plan, &world.daily, &other)),
        ["2027-01-18", "2027-02-18", "2027-03-18"]
    );
    assert!(moves(&plan, &world.daily, &world.fund).is_empty());

    Ok(())
}

/// Two edits sent at the same moment, one for each side, both count: the second waits on the lock
/// and reads what the first wrote, not what it was validated against.
#[laravel::test]
async fn takes_the_transfers_edits_one_at_a_time_before_reading_the_side_left_alone(
    app: Application,
) -> laravel::Result<()> {
    let world = contribution(&app).await?;
    let other = world.other_fund().await?;
    let locked = Arc::new(AtomicBool::new(false));
    let read_after_the_lock = Arc::new(AtomicBool::new(false));
    let (seen, read) = (Arc::clone(&locked), Arc::clone(&read_after_the_lock));
    laravel::db::manager().before_executing(move |query| {
        let sql = query.sql.to_lowercase();
        if sql.contains("for update") && sql.contains("accounts") {
            seen.store(true, Ordering::SeqCst);
        } else if sql.starts_with("select") && sql.contains("forecast_transfer_adjustments") {
            read.store(seen.load(Ordering::SeqCst), Ordering::SeqCst);
        }

        Ok(())
    });

    world.adjusted(&app, json!({ "new_to_account_id": other.id })).await;

    assert!(locked.load(Ordering::SeqCst));
    assert!(read_after_the_lock.load(Ordering::SeqCst));

    Ok(())
}

#[laravel::test]
async fn counts_what_already_went_between_the_new_accounts_against_the_figure_the_user_set(
    app: Application,
) -> laravel::Result<()> {
    let world = contribution(&app).await?;
    let other = world.other_fund().await?;
    // 300 already went to the new fund this month; the contribution of 200 is moved there and raised
    // to 400.
    move_between(&world.cash, &other, "2026-12-04", 30_000).await?;
    world
        .adjusted(
            &app,
            json!({ "new_to_account_id": other.id, "amount": 40_000, "scope": "month" }),
        )
        .await;

    let plan = world.plan().await?;
    let estimate = december(&plan)[0];

    // 100 are left of the 400, not the 200 the history gives less what it could take of the payment.
    assert_eq!(
        (estimate.planned, estimate.moved, estimate.amount),
        (40_000, 30_000, 10_000)
    );
    assert_eq!(
        moves_in(&plan, &world.cash, &other, "2026-12"),
        dated(&[("2026-12-18", 10_000)])
    );

    Ok(())
}

#[laravel::test]
async fn gives_a_stopped_transfer_none_of_what_already_went_between_the_accounts_it_shares_with_another(
    app: Application,
) -> laravel::Result<()> {
    let world = contribution(&app).await?;
    let other = world.other_fund().await?;
    let pension = world.pension().await?;
    // Both routines are moved to the new fund; the first one is stopped this month, and 200 already
    // went.
    move_between(&world.cash, &other, "2026-12-04", 20_000).await?;
    adjusted(
        &app,
        &world.user,
        &world.cash,
        &pension,
        json!({ "new_to_account_id": other.id, "amount": 0, "scope": "month" }),
    )
    .await;
    world.adjusted(&app, json!({ "new_to_account_id": other.id })).await;

    let plan = world.plan().await?;
    let learnt_to = |account: &Account| {
        december(&plan)
            .into_iter()
            .find(|estimate| estimate.learnt_pair().1 == account.id)
            .expect("the estimate")
    };

    // The payment is the running contribution's: nothing is left of it, and the stopped one took
    // nothing.
    let stopped = learnt_to(&pension);
    assert!(stopped.stopped);
    assert_eq!((stopped.moved, stopped.amount), (0, 0));
    let running = learnt_to(&world.fund);
    assert_eq!((running.moved, running.amount), (20_000, 0));

    Ok(())
}

#[laravel::test]
async fn reads_this_month_on_the_owners_calendar_on_either_side_of_utc(app: Application) -> laravel::Result<()> {
    for (timezone, now, over, in_progress) in [
        ("Pacific/Auckland", "2026-11-30T11:30:00Z", "2026-11", "2026-12"),
        ("America/Los_Angeles", "2026-12-01T07:30:00Z", "2026-10", "2026-11"),
    ] {
        let mut world = contribution(&app).await?;
        move_between(&world.cash, &world.fund, "2026-08-18", 20_000).await?;
        travel(&app, now);
        update!(world.user { timezone: Some(timezone.to_owned()) }).await?;

        // A month that is over for the owner cannot change; theirs in progress can.
        adjust(
            &app,
            &world.user,
            &world.cash,
            &world.fund,
            json!({ "amount": 0, "month": over }),
        )
        .await
        .assert_invalid(&["month"]);
        world
            .adjusted(&app, json!({ "amount": 0, "month": in_progress, "scope": "month" }))
            .await;

        let stored = only_one_stored().await?;
        assert_eq!(stored.starts_on, day(&format!("{in_progress}-01")), "{timezone}");
        let plan = world.plan().await?;
        assert!(
            plan.transfer_estimates
                .iter()
                .any(|estimate| estimate.month == in_progress && estimate.stopped),
            "{timezone}"
        );
        stored.delete().await?;
    }

    Ok(())
}

#[laravel::test]
async fn refuses_what_cannot_be_saved_and_writes_nothing(app: Application) -> laravel::Result<()> {
    let world = contribution(&app).await?;
    let dollars = create!(Account::factory() {
        user_id: world.user.id,
        r#type: AccountType::Savings,
        currency_code: "USD",
    })
    .await?;
    let left_out = account(&world.user, "Left out", AccountType::Savings, "2026-12-09", 0).await?;
    create!(ForecastAccountSetting::factory() { account_id: left_out.id, included: false }).await?;
    let (cash, fund) = (world.cash.id, world.fund.id);

    for (data, field) in [
        (json!({}), "amount"),
        (json!({ "amount": -1 }), "amount"),
        (json!({ "amount": 100_000_000_000_001_i64 }), "amount"),
        (json!({ "amount": 100, "estimate": true }), "amount"),
        (json!({ "amount": 0, "month": "2026-11" }), "month"),
        (json!({ "amount": 0, "month": "December" }), "month"),
        (json!({ "amount": 0, "scope": "always" }), "scope"),
        (
            json!({ "new_from_account_id": cash, "new_to_account_id": cash }),
            "new_to_account_id",
        ),
        (json!({ "new_to_account_id": cash }), "new_to_account_id"),
        (json!({ "new_from_account_id": fund }), "new_from_account_id"),
        (json!({ "new_to_account_id": dollars.id }), "new_to_account_id"),
        (json!({ "new_to_account_id": left_out.id }), "new_to_account_id"),
        (json!({ "new_to_account_id": "nobody" }), "new_to_account_id"),
    ] {
        adjust(&app, &world.user, &world.cash, &world.fund, data)
            .await
            .assert_invalid(&[field]);
    }

    assert!(stored().await?.is_empty());

    // The largest figure an edit takes.
    world.adjusted(&app, json!({ "amount": 100_000_000_000_000_i64 })).await;
    assert_eq!(only_one_stored().await?.amount, Some(100_000_000_000_000));

    Ok(())
}

#[laravel::test]
async fn reads_a_pair_the_user_moves_nothing_between_as_a_transfer_that_does_not_exist(
    app: Application,
) -> laravel::Result<()> {
    let world = contribution(&app).await?;

    // The other way round, and an account with no transfer at all.
    for (from, to) in [(&world.fund, &world.cash), (&world.cash, &world.daily)] {
        adjust(&app, &world.user, from, to, json!({ "amount": 0 }))
            .await
            .assert_not_found();
        undo(&app, &world.user, from, to, "2026-12").await.assert_not_found();
    }

    assert!(stored().await?.is_empty());

    Ok(())
}

#[laravel::test]
async fn does_nothing_with_an_adjustment_whose_pair_the_history_no_longer_moves(
    app: Application,
) -> laravel::Result<()> {
    let world = contribution(&app).await?;
    world.adjusted(&app, json!({ "amount": 0 })).await;
    travel(&app, "2027-03-10T12:00:00Z");

    // Three complete months without the contribution: the estimate is gone, and its row with it.
    assert!(world.plan().await?.transfer_estimates.is_empty());
    assert_eq!(stored().await?.len(), 1);

    Ok(())
}

// ---------------------------------------------------------------------------------------------
// A routine that moved to another account
// ---------------------------------------------------------------------------------------------

/// Every salary lands in a business account and is moved on to a broker's cash account the same
/// day; from there a monthly budget goes to the joint account on the 25th and a smaller one comes
/// back to the business account on the 27th. From December the user does all of it through another
/// broker account, which the history knows nothing about yet.
struct Routine {
    user: User,
    business: Account,
    broker: Account,
    new_broker: Account,
    joint: Account,
}

async fn routine(app: &Application) -> laravel::Result<Routine> {
    travel(app, "2026-12-10T12:00:00Z");
    let user = forecast_user().await?;
    let business = account(&user, "Business", AccountType::Checking, "2026-12-09", 40_000).await?;
    let broker = account(&user, "Broker personal", AccountType::Savings, "2026-12-09", 1_000_000).await?;
    let new_broker = account(&user, "Broker joint", AccountType::Savings, "2026-12-09", 200_000).await?;
    let joint = account(&user, "Joint", AccountType::Checking, "2026-12-09", 100_000).await?;
    let salary = category(&user, CategoryType::Income, "Salary").await?;
    let company = category(&user, CategoryType::Expense, "Company").await?;
    for month in ["2026-09", "2026-10", "2026-11"] {
        charge(&business, &format!("{month}-20"), 300_000, Some(&salary)).await?;
        move_between(&business, &broker, &format!("{month}-20"), 300_000).await?;
        move_between(&broker, &joint, &format!("{month}-25"), 240_000).await?;
        move_between(&broker, &business, &format!("{month}-27"), 45_000).await?;
        charge(&business, &format!("{month}-12"), -45_000, Some(&company)).await?;
    }

    Ok(Routine {
        user,
        business,
        broker,
        new_broker,
        joint,
    })
}

fn monthly(day: &str, amount: i64) -> Vec<(String, i64)> {
    SHOWN.iter().map(|month| (format!("{month}-{day}"), amount)).collect()
}

impl Routine {
    async fn plan(&self) -> laravel::Result<ForecastPlan> {
        plan_over(&self.user, 4).await
    }

    /// The three transfers through the new broker account from the month on.
    async fn move_from(&self, app: &Application, month: &str) {
        for (from, to, new_from, new_to) in [
            (&self.business, &self.broker, &self.business, &self.new_broker),
            (&self.broker, &self.joint, &self.new_broker, &self.joint),
            (&self.broker, &self.business, &self.new_broker, &self.business),
        ] {
            adjusted(
                app,
                &self.user,
                from,
                to,
                json!({ "month": month, "new_from_account_id": new_from.id, "new_to_account_id": new_to.id }),
            )
            .await;
        }
    }
}

fn transfers_of(months: &[ProjectedMonth]) -> Vec<i64> {
    months.iter().map(|month| month.transfers).collect()
}

fn touches(plan: &ForecastPlan, account: &Account) -> bool {
    let id = account.id.to_string();

    plan.input
        .occurrences
        .iter()
        .any(|occurrence| occurrence.account_id == id || occurrence.destination_account_id.as_ref() == Some(&id))
}

/// The months a following transfer is bounded to, by its destination.
fn windows(plan: &ForecastPlan) -> Vec<(&str, Option<&str>, Option<&str>)> {
    plan.input
        .following_transfers
        .iter()
        .map(|transfer| {
            (
                transfer.destination_account_id.as_str(),
                transfer.from_month.as_deref(),
                transfer.until_month.as_deref(),
            )
        })
        .collect()
}

#[laravel::test]
async fn moves_the_sweep_and_the_budgets_back_to_the_new_account_with_the_same_total_and_the_same_business_account(
    app: Application,
) -> laravel::Result<()> {
    let world = routine(&app).await?;
    let before = world.plan().await?;
    assert_eq!(moves(&before, &world.business, &world.broker), monthly("20", 300_000));
    assert_eq!(moves(&before, &world.broker, &world.joint), monthly("25", 240_000));
    assert_eq!(moves(&before, &world.broker, &world.business), monthly("27", 45_000));
    assert!(!touches(&before, &world.new_broker));

    world.move_from(&app, "2026-12").await;

    // The same days and amounts, through the new account; the old one moves nothing.
    let after = world.plan().await?;
    assert_eq!(
        moves(&after, &world.business, &world.new_broker),
        monthly("20", 300_000)
    );
    assert_eq!(moves(&after, &world.new_broker, &world.joint), monthly("25", 240_000));
    assert_eq!(moves(&after, &world.new_broker, &world.business), monthly("27", 45_000));
    assert!(!touches(&after, &world.broker));
    // The total, the business account (its minimum included) and the joint one do not change.
    assert_eq!(project(&after.input).total, project(&before.input).total);
    for account in [&world.business, &world.joint] {
        assert_eq!(months_of(&after, account), months_of(&before, account));
    }
    // What the old broker account moved, the new one moves; the old one stays level.
    assert_eq!(
        transfers_of(&months_of(&after, &world.new_broker)),
        transfers_of(&months_of(&before, &world.broker))
    );
    assert!(
        months_of(&after, &world.broker)
            .iter()
            .all(|month| month.transfers == 0 && month.close == 1_000_000)
    );
    // The sweep still follows the salary, at the share it learnt.
    assert_eq!(
        json!(after.input.following_transfers),
        json!([{
            "itemId": format!(
                "transfer-estimate:{}:{}:{}:{}",
                world.business.id, world.new_broker.id, world.business.id, world.broker.id
            ),
            "accountId": world.business.id,
            "destinationAccountId": world.new_broker.id,
            "sharePpm": 1_000_000,
            "pending": 0,
        }])
    );

    Ok(())
}

#[laravel::test]
async fn shows_the_moved_transfers_on_the_new_accounts_page_each_under_the_pair_its_history_is_on(
    app: Application,
) -> laravel::Result<()> {
    let world = routine(&app).await?;
    world.move_from(&app, "2026-12").await;

    let forecast = page(&world.user, &world.new_broker).await?.forecast;
    let rows = forecast["plan"]["transfers"].as_array().expect("rows");

    let mut pairs: Vec<String> = rows
        .iter()
        .map(|row| {
            format!(
                "{}|{}",
                row["transfer"]["fromAccountId"].as_str().expect("an id"),
                row["transfer"]["toAccountId"].as_str().expect("an id")
            )
        })
        .collect();
    pairs.sort();
    let mut expected = [
        (&world.business, &world.broker),
        (&world.broker, &world.joint),
        (&world.broker, &world.business),
    ]
    .map(|(from, to)| format!("{}|{}", from.id, to.id));
    expected.sort();
    assert_eq!(pairs, expected);
    let sweep = rows.iter().find(|row| row["direction"] == "in").expect("the sweep");
    assert_eq!(sweep["counterpartyName"], "Business");
    assert_eq!(
        sweep["amounts"],
        json!({ "2026-12": 300_000, "2027-01": 300_000, "2027-02": 300_000, "2027-03": 300_000 })
    );
    assert_eq!(sweep["transfer"]["followsIncome"], true);
    assert_eq!(sweep["transfer"]["adjustedMonths"], json!(SHOWN));
    assert_eq!(
        page(&world.user, &world.broker).await?.forecast["plan"]["transfers"],
        json!([])
    );

    Ok(())
}

#[laravel::test]
async fn moves_the_routine_from_a_later_month_and_until_then_it_goes_where_the_history_has_it(
    app: Application,
) -> laravel::Result<()> {
    let world = routine(&app).await?;
    world.move_from(&app, "2027-02").await;

    let plan = world.plan().await?;

    assert_eq!(
        days(moves(&plan, &world.business, &world.broker)),
        ["2026-12-20", "2027-01-20"]
    );
    assert_eq!(
        days(moves(&plan, &world.business, &world.new_broker)),
        ["2027-02-20", "2027-03-20"]
    );
    assert_eq!(
        days(moves(&plan, &world.broker, &world.joint)),
        ["2026-12-25", "2027-01-25"]
    );
    assert_eq!(
        days(moves(&plan, &world.new_broker, &world.joint)),
        ["2027-02-25", "2027-03-25"]
    );
    // Each end of the sweep moves in its own months only.
    assert_eq!(
        windows(&plan),
        [
            (world.broker.id.to_string().as_str(), None, Some("2027-01")),
            (world.new_broker.id.to_string().as_str(), Some("2027-02"), None),
        ]
    );

    Ok(())
}

#[laravel::test]
async fn stops_the_sweep_for_one_month_the_salary_stays_in_the_business_account_and_is_swept_nowhere(
    app: Application,
) -> laravel::Result<()> {
    let world = routine(&app).await?;
    let was = world.plan().await?;

    adjusted(
        &app,
        &world.user,
        &world.business,
        &world.broker,
        json!({ "amount": 0, "month": "2027-01", "scope": "month" }),
    )
    .await;

    let plan = world.plan().await?;
    assert_eq!(
        days(moves(&plan, &world.business, &world.broker)),
        ["2026-12-20", "2027-02-20", "2027-03-20"]
    );
    let (business_was, business) = (
        month_of(&was, &world.business, "2027-01"),
        month_of(&plan, &world.business, "2027-01"),
    );
    assert_eq!(business.close, business_was.close + 300_000);
    assert_eq!(business.income, business_was.income);
    assert_eq!(
        month_of(&plan, &world.broker, "2027-01").close,
        month_of(&was, &world.broker, "2027-01").close - 300_000
    );
    let closes =
        |plan: &ForecastPlan| -> Vec<i64> { project(&plan.input).total.iter().map(|month| month.close).collect() };
    assert_eq!(closes(&plan), closes(&was));
    // The salary that stays is estimated income like any other: its band counts again.
    assert!(business.pessimistic_min < business_was.pessimistic_min);
    let broker = world.broker.id.to_string();
    assert_eq!(
        windows(&plan),
        [
            (broker.as_str(), None, Some("2026-12")),
            (broker.as_str(), Some("2027-02"), None),
        ]
    );
    // The page's own input carries the same definitions, for the client engine.
    let input = page(&world.user, &world.business)
        .await?
        .projection_input
        .expect("an input");
    assert_eq!(input["followingTransfers"], json!(plan.input.following_transfers));

    Ok(())
}

#[laravel::test]
async fn stops_the_sweep_from_december_on_and_keeps_its_row_which_still_says_it_follows_income(
    app: Application,
) -> laravel::Result<()> {
    let world = routine(&app).await?;
    adjusted(
        &app,
        &world.user,
        &world.business,
        &world.broker,
        json!({ "amount": 0 }),
    )
    .await;

    let plan = world.plan().await?;
    let forecast = page(&world.user, &world.business).await?.forecast;
    let row = forecast["plan"]["transfers"]
        .as_array()
        .expect("rows")
        .iter()
        .find(|row| row["direction"] == "out")
        .expect("the sweep");

    assert!(moves(&plan, &world.business, &world.broker).is_empty());
    assert!(plan.input.following_transfers.is_empty());
    assert_eq!(row["transfer"]["followsIncome"], true);
    assert_eq!(row["transfer"]["stoppedMonths"], json!(SHOWN));

    Ok(())
}

#[laravel::test]
async fn takes_no_figure_for_a_transfer_that_follows_income_and_no_other_account_for_its_income_to_land_in(
    app: Application,
) -> laravel::Result<()> {
    let world = routine(&app).await?;
    adjust(
        &app,
        &world.user,
        &world.business,
        &world.broker,
        json!({ "amount": 100_000 }),
    )
    .await
    .assert_invalid(&["amount"]);
    adjust(
        &app,
        &world.user,
        &world.business,
        &world.broker,
        json!({ "new_from_account_id": world.joint.id, "new_to_account_id": world.new_broker.id }),
    )
    .await
    .assert_invalid(&["new_from_account_id"]);
    assert!(stored().await?.is_empty());

    // One stored from when the pair did not follow income yet is left aside.
    create!(ForecastTransferAdjustment::factory() {
        user_id: world.user.id,
        from_account_id: world.business.id,
        to_account_id: world.broker.id,
        starts_on: day("2026-12-01"),
        amount: Some(100_000_i64),
    })
    .await?;
    create!(ForecastTransferAdjustment::factory() {
        user_id: world.user.id,
        from_account_id: world.business.id,
        to_account_id: world.broker.id,
        starts_on: day("2026-12-01"),
        amount: None,
        new_from_account_id: Some(world.joint.id),
        new_to_account_id: Some(world.new_broker.id),
    })
    .await?;

    let plan = world.plan().await?;

    // The figure does nothing; the accounts keep the one the salary lands in.
    assert_eq!(moves(&plan, &world.business, &world.new_broker), monthly("20", 300_000));
    assert!(moves(&plan, &world.joint, &world.new_broker).is_empty());

    Ok(())
}

// ---------------------------------------------------------------------------------------------
// Whose transfers, and whose rows
// ---------------------------------------------------------------------------------------------

/// The contribution's pair, stopped from December on by `user` in `space`.
async fn stopped_by(world: &Contribution, user: Uuid, space: Option<Uuid>) -> laravel::Result<()> {
    create!(ForecastTransferAdjustment::factory() {
        user_id: user,
        space_id: space,
        from_account_id: world.cash.id,
        to_account_id: world.fund.id,
        starts_on: day("2026-12-01"),
    })
    .await?;

    Ok(())
}

#[laravel::test]
async fn reads_only_the_users_own_adjustments_in_the_space_the_forecast_is_of(app: Application) -> laravel::Result<()> {
    let world = contribution(&app).await?;
    let stranger = forecast_user().await?;
    // Someone else's row on the same pair, and the user's own under another space: neither counts.
    stopped_by(&world, stranger.id, world.user.current_space_id).await?;
    stopped_by(&world, world.user.id, Some(Uuid::from_u128(7))).await?;

    assert_eq!(world.moves().await?, monthly("18", 20_000));

    Ok(())
}

/// A checking and a savings account of `user` in `space`, with a transfer of 300 each month.
async fn usual_transfer(user: &User, space: Uuid) -> laravel::Result<(Account, Account)> {
    let in_space = async |name: &str, kind: AccountType| {
        create!(Account::factory() {
            user_id: user.id,
            space_id: Some(space),
            name: name,
            r#type: kind,
            currency_code: "EUR",
        })
        .await
    };
    let checking = in_space("Checking", AccountType::Checking).await?;
    let savings = in_space("Savings", AccountType::Savings).await?;
    for on in ["2026-09-20", "2026-10-20", "2026-11-20"] {
        for (account, amount) in [(&checking, -30_000), (&savings, 30_000)] {
            create!(app::models::Transaction::factory() {
                user_id: user.id,
                space_id: Some(space),
                account_id: account.id,
                category_id: None,
                transaction_date: day(on),
                amount,
                currency_code: "EUR",
            })
            .await?;
        }
    }

    Ok((checking, savings))
}

#[laravel::test]
async fn a_usual_transfer_of_someone_else_or_of_another_space_reads_as_missing_and_its_accounts_are_refused(
    app: Application,
) -> laravel::Result<()> {
    travel(&app, "2026-12-10T12:00:00Z");
    let mut user = forecast_user().await?;
    let stranger = forecast_user().await?;
    let (stranger_space, own_other) = (
        space_of(&stranger),
        create!(Space::factory() { owner_id: user.id }).await?,
    );
    let shared = create!(Space::factory() { owner_id: stranger.id }).await?;
    let personal = space_of(&user);
    let mine = usual_transfer(&user, personal).await?;
    let foreign = [
        ("a stranger's", usual_transfer(&stranger, stranger_space).await?),
        ("their own in another space", usual_transfer(&user, own_other.id).await?),
        ("another member's", usual_transfer(&stranger, shared.id).await?),
    ];
    update!(user {
        current_space_id: Some(personal)
    })
    .await?;

    for (whose, (from, to)) in &foreign {
        // Theirs is stopped already: undoing it must not reach their row.
        create!(ForecastTransferAdjustment::factory() {
            user_id: from.user_id,
            space_id: from.space_id,
            from_account_id: from.id,
            to_account_id: to.id,
        })
        .await?;
        let before = json!(stored().await?);

        adjust(&app, &user, from, to, json!({ "amount": 0 }))
            .await
            .assert_not_found();
        undo(&app, &user, from, to, "2026-12").await.assert_not_found();
        // One end the user's own, the other theirs: still no transfer of the user's.
        adjust(&app, &user, &mine.0, to, json!({ "amount": 0 }))
            .await
            .assert_not_found();
        for field in ["new_from_account_id", "new_to_account_id"] {
            adjust(&app, &user, &mine.0, &mine.1, json!({ field: from.id }))
                .await
                .assert_invalid(&[field]);
        }

        assert_eq!(json!(stored().await?), before, "{whose}");
        ForecastTransferAdjustment::query().delete().await?;
    }

    // The same requests on the user's own transfer.
    adjusted(&app, &user, &mine.0, &mine.1, json!({ "amount": 0 })).await;
    let row = only_one_stored().await?;
    assert_eq!((row.user_id, row.space_id), (user.id, Some(personal)));
    assert_eq!((row.from_account_id, row.to_account_id), (mine.0.id, mine.1.id));
    undo(&app, &user, &mine.0, &mine.1, "2026-12").await.assert_redirect();
    assert!(stored().await?.is_empty());

    Ok(())
}

#[laravel::test]
async fn an_archived_account_is_refused_as_where_a_transfer_goes(app: Application) -> laravel::Result<()> {
    let world = contribution(&app).await?;
    let mut other = world.other_fund().await?;
    update!(other {
        archived_at: Some(laravel::now().timestamp())
    })
    .await?;

    adjust(
        &app,
        &world.user,
        &world.cash,
        &world.fund,
        json!({ "new_to_account_id": other.id }),
    )
    .await
    .assert_invalid(&["new_to_account_id"]);

    assert!(stored().await?.is_empty());

    Ok(())
}

#[laravel::test]
async fn without_the_forecast_flag_both_requests_are_a_404_and_write_nothing(app: Application) -> laravel::Result<()> {
    let world = contribution(&app).await?;
    world.user.features().deactivate(app::features::forecast).await?;

    adjust(&app, &world.user, &world.cash, &world.fund, json!({ "amount": 0 }))
        .await
        .assert_not_found();
    undo(&app, &world.user, &world.cash, &world.fund, "2026-12")
        .await
        .assert_not_found();

    assert!(stored().await?.is_empty());

    Ok(())
}

#[laravel::test]
async fn starting_over_deletes_the_users_adjustments_in_the_space_and_no_others(
    app: Application,
) -> laravel::Result<()> {
    let world = contribution(&app).await?;
    let stranger = forecast_user().await?;
    let elsewhere = Uuid::from_u128(7);
    stopped_by(&world, world.user.id, world.user.current_space_id).await?;
    stopped_by(&world, world.user.id, Some(elsewhere)).await?;
    stopped_by(&world, stranger.id, world.user.current_space_id).await?;

    start_over::start_over(&world.user, space_of(&world.user)).await?;

    let mut left: Vec<(Uuid, Option<Uuid>)> = stored()
        .await?
        .into_iter()
        .map(|row| (row.user_id, row.space_id))
        .collect();
    left.sort();
    let mut expected = vec![
        (world.user.id, Some(elsewhere)),
        (stranger.id, world.user.current_space_id),
    ];
    expected.sort();
    assert_eq!(left, expected);

    Ok(())
}
