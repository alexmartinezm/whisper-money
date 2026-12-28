//! Both engines work the transfers that follow income out from the input's own income and mark them;
//! the income's part of the band then counts, in the pessimistic minimum, only on the income that
//! stays. `resources/js/lib/forecast/following-parity.test.ts` reads the same fixtures.

use app::services::forecast::following::derive;
use app::services::forecast::occurrences::Occurrence;
use app::services::forecast::projector::{ProjectionInput, project};
use laravel::time::civil::date;
use serde_json::{Value, json};

fn fixtures() -> Vec<Value> {
    serde_json::from_str(include_str!("../../tests/Fixtures/forecast-following-parity.json")).expect("the fixtures")
}

fn fixture(name: &str) -> Value {
    fixtures()
        .into_iter()
        .find(|fixture| fixture["name"] == name)
        .unwrap_or_else(|| panic!("no fixture {name}"))
}

fn input_of(fixture: &Value) -> ProjectionInput {
    serde_json::from_value(fixture["input"].clone()).expect("an input")
}

fn worked_out(input: &ProjectionInput) -> Value {
    serde_json::to_value(derive(input).occurrences).expect("occurrences")
}

#[test]
fn works_out_and_projects_a_transfer_that_follows_income_the_same_way_the_client_engine_does() {
    let fixtures = fixtures();
    assert!(fixtures.len() > 10);

    for fixture in &fixtures {
        let input = input_of(fixture);

        assert_eq!(
            worked_out(&input),
            fixture["expected"]["occurrences"],
            "{}",
            fixture["name"]
        );
        assert_eq!(
            serde_json::to_value(project(&input)).expect("a projection"),
            fixture["expected"]["projection"],
            "{}",
            fixture["name"]
        );
    }
}

#[test]
fn changes_nothing_when_it_works_its_own_result_out_again() {
    for fixture in fixtures() {
        let input = ProjectionInput {
            occurrences: serde_json::from_value(fixture["expected"]["occurrences"].clone()).expect("occurrences"),
            ..input_of(&fixture)
        };

        assert_eq!(
            worked_out(&input),
            fixture["expected"]["occurrences"],
            "{}",
            fixture["name"]
        );
    }
}

/// The transfers worked out in a fixture, as "date destination amount".
fn moved(name: &str) -> Vec<String> {
    let occurrences: Vec<Occurrence> =
        serde_json::from_value(fixture(name)["expected"]["occurrences"].clone()).expect("occurrences");

    occurrences
        .iter()
        .filter(|occurrence| occurrence.follows_income && occurrence.item_id.starts_with("transfer-estimate:"))
        .map(|occurrence| {
            let destination = occurrence.destination_account_id.as_deref().expect("a destination");
            format!("{} {} {}", occurrence.date, &destination[..4], -occurrence.amount)
        })
        .collect()
}

#[test]
fn keeps_the_worked_out_transfers_figured_by_hand() {
    // 899,999 millionths of 3,000.00 is 2,699.99; April's 5th is gone by the 10th, June has no 31st.
    assert_eq!(
        moved(
            "works a following transfer out from the income: estimates on their day, the start month's days left, an estimate without a day, a line's income"
        ),
        [
            "2027-04-10 savi 269999",
            "2027-05-05 savi 269999",
            "2027-05-20 savi 89999",
            "2027-05-31 savi 45000",
            "2027-06-30 savi 269999",
        ]
    );
    assert_eq!(
        moved("two following transfers out of one account never move more than landed, the first one first"),
        ["2027-04-15 savi 70000", "2027-04-15 fund 30001"]
    );
    assert!(moved("an income that is gone takes what followed it along: the stale occurrence is dropped").is_empty());
    // Half of the 400 landing on the 10th, and the 1,000 still to move.
    assert_eq!(
        moved("what an income already received still has to move leaves on the start date, with what lands that day"),
        ["2027-04-10 savi 120000"]
    );
    assert_eq!(
        moved("a share stays exact on an amount whose product with a million passes 2^53"),
        ["2027-04-15 savi 9999990000"]
    );
    // The 400 that come back that day are not income: only the 3,000 move on.
    assert_eq!(
        moved(
            "what comes back from the account the income moves on to is a transfer of its own, not income to move on again"
        ),
        ["2027-04-28 savi 300000"]
    );
    // Nine tenths of each 3,000, but for May: the user stopped it that month.
    assert_eq!(
        moved(
            "a following transfer the user stopped for one month moves nothing in it: the income stays, with its band"
        ),
        ["2027-04-28 savi 270000", "2027-06-28 savi 270000"]
    );
    // Half of each income; the 1,000 still to move leave to where it went at the start.
    assert_eq!(
        moved(
            "a following transfer moved to another account from a month on: each end moves in its own months, and what was still to move leaves with the one in force at the start"
        ),
        [
            "2027-04-10 savi 100000",
            "2027-04-28 savi 150000",
            "2027-05-10 fund 20000",
            "2027-05-28 fund 150000",
            "2027-06-28 fund 150000",
        ]
    );
    assert_eq!(
        moved(
            "a following transfer that only starts in a later month leaves the start date alone, whatever was still to move"
        ),
        ["2027-05-28 savi 150000"]
    );
}

#[test]
fn leaves_a_stopped_months_income_where_it_landed_with_the_whole_of_its_band() {
    let fixture = fixture(
        "a following transfer the user stopped for one month moves nothing in it: the income stays, with its band",
    );
    let months = project(&input_of(&fixture)).accounts.remove(0).months;

    // 500 to start with and 3,000 on each 28th: 2,700 move on in April and June, nothing in May. A
    // tenth of the income that stays is exposed: 300 of it in April and June, the whole 3,000 in May.
    let figures: Vec<_> = months
        .iter()
        .map(|month| {
            (
                month.month.as_str(),
                month.min,
                month.close,
                month.transfers,
                month.pessimistic_min,
            )
        })
        .collect();
    assert_eq!(
        figures,
        [
            ("2027-04", 50_000, 80_000, -270_000, 50_000 - 3000),
            ("2027-05", 80_000, 380_000, 0, 80_000 - 30_000),
            ("2027-06", 380_000, 410_000, -270_000, 380_000 - 3000),
        ]
    );
}

#[test]
fn keeps_the_figures_worked_out_by_hand() {
    let april = |name: &str| project(&input_of(&fixture(name))).accounts.remove(0).months.remove(0);
    let figures = |name: &str| {
        let month = april(name);
        (month.min, month.band, month.pessimistic_min)
    };

    // 500 less 27 days of a 200 month is 320. The band is 80 of spend and 300 of income: a tenth of
    // the 3,000 estimated, or of what stays of it.
    assert_eq!(
        figures("the income's band counts only on the estimated income a following transfer leaves behind"),
        (32_000, 38_000, 32_000 - 8000 - 3000)
    );
    assert_eq!(
        figures("a small following transfer leaves most of the income's band in place"),
        (32_000, 38_000, 32_000 - 8000 - 27_000)
    );
    assert_eq!(
        figures(
            "a transfer that does not follow income leaves the band whole, and so does a marked one without its definition"
        ),
        (32_000, 38_000, 32_000 - 38_000)
    );
    // 5.00 to start with, a line's 1,000 half moved on, and an estimated 200 half moved on: 100 of
    // estimate stays exposed.
    assert_eq!(
        figures("what follows a line's income takes nothing off the band of the income that is estimated"),
        (500, 2000, 500 - 1000)
    );
    // 200 to start with and the same 200 month of spend; the 3,000 go on and 400 come back.
    let back = april(
        "what comes back from the account the income moves on to is a transfer of its own, not income to move on again",
    );
    assert_eq!(
        (back.min, back.transfers, back.close),
        (2000, -260_000, 20_000 + 300_000 - 20_000 - 260_000)
    );
}

#[test]
fn never_narrows_a_totals_band_there_the_money_only_changed_accounts() {
    for fixture in fixtures() {
        let total = project(&input_of(&fixture)).total.remove(0);

        assert_eq!(total.pessimistic_min, total.min - total.band, "{}", fixture["name"]);
    }
}

#[test]
fn sends_the_mark_only_when_the_transfer_follows_income() {
    let plain = Occurrence {
        item_id: "line".to_owned(),
        account_id: "current".to_owned(),
        destination_account_id: Some("savings".to_owned()),
        date: date(2027, 4, 28),
        occurrence_date: date(2027, 4, 28),
        amount: -1000,
        follows_income: false,
    };
    let following = Occurrence {
        follows_income: true,
        ..plain.clone()
    };

    assert_eq!(json!(plain).get("followsIncome"), None);
    assert_eq!(json!(following)["followsIncome"], true);
    assert_eq!(
        serde_json::from_value::<Occurrence>(json!(following)).expect("an occurrence"),
        following
    );
}
