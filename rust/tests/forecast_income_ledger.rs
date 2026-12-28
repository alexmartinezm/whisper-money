//! Which income a transfer moved on, as the forecast learns it.

use std::collections::HashMap;

use app::services::forecast::income_ledger::{IncomeLedger, IncomeShare, Pair};
use laravel::str::Uuid;

use crate::support::forecast_transfers::day;

const A: Uuid = Uuid::from_u128(1);
const B: Uuid = Uuid::from_u128(2);

fn ledger(from: &str, to: &str, income: &[(&str, i64)]) -> IncomeLedger {
    let mut ledger = IncomeLedger::new(day(from), day(to));
    for (date, amount) in income {
        ledger.land(A, day(date), *amount);
    }

    ledger
}

fn moves(share_ppm: i64, pending: i64) -> HashMap<Pair, IncomeShare> {
    HashMap::from([((A, B), IncomeShare { share_ppm, pending })])
}

/// A pay of 1,000 on 10 September, and what the ledger says of the transfers that followed it.
fn after_pay(transfers: &[(&str, i64)], later_income: &[(&str, i64)]) -> HashMap<Pair, IncomeShare> {
    let income = [&[("2026-09-10", 100_000)], later_income].concat();
    let mut ledger = ledger("2026-09-01", "2026-09-30", &income);
    for (date, amount) in transfers {
        ledger.move_out((A, B), day(date), *amount, true);
    }

    ledger.following(day("2026-10-15"))
}

#[test]
fn works_a_share_out_of_amounts_whose_product_with_a_million_passes_the_top_of_an_integer() {
    let days = ["2026-09-20", "2026-10-20", "2026-11-20"];
    let mut ledger = ledger("2026-09-01", "2026-11-30", &days.map(|date| (date, 4_000_000_000_000)));
    for date in days {
        ledger.move_out((A, B), day(date), 4_000_000_000_000, true);
    }

    assert_eq!(ledger.following(day("2026-12-09")), moves(1_000_000, 0));
}

#[test]
fn reaches_an_income_that_waited_up_to_ten_days_and_left_with_the_next_one() {
    assert_eq!(
        after_pay(&[("2026-09-20", 150_000)], &[("2026-09-20", 50_000)]),
        moves(1_000_000, 0)
    );
    assert!(after_pay(&[("2026-09-21", 150_000)], &[("2026-09-21", 50_000)]).is_empty());
}

#[test]
fn does_not_reach_it_for_a_transfer_that_moves_on_no_income_of_its_own_days_that_is_a_standing_order() {
    assert!(after_pay(&[("2026-09-16", 100_000)], &[]).is_empty());
    assert!(after_pay(&[("2026-09-16", 60_000)], &[]).is_empty());
}

#[test]
fn reaches_an_income_that_waited_only_whole() {
    assert!(after_pay(&[("2026-09-20", 120_000)], &[("2026-09-20", 50_000)]).is_empty());
}

#[test]
fn leaves_what_a_transfer_left_behind_to_a_later_one_only_for_three_days() {
    assert_eq!(
        after_pay(&[("2026-09-10", 40_000), ("2026-09-13", 60_000)], &[]),
        moves(1_000_000, 0)
    );
    assert!(after_pay(&[("2026-09-10", 40_000), ("2026-09-14", 60_000)], &[]).is_empty());
}

#[test]
fn takes_a_transfer_of_the_first_days_after_the_months_for_the_share_never_as_a_month_of_its_own() {
    // September took 100 more than had come in. November's pay waited and left with the 200 of 7
    // December: it is no third month to outvote September.
    let mut ledger = ledger(
        "2026-09-01",
        "2026-11-30",
        &[
            ("2026-09-10", 100_000),
            ("2026-10-10", 100_000),
            ("2026-11-30", 100_000),
            ("2026-12-07", 20_000),
        ],
    );
    ledger.move_out((A, B), day("2026-09-10"), 110_000, true);
    ledger.move_out((A, B), day("2026-10-10"), 100_000, true);
    ledger.move_out((A, B), day("2026-12-07"), 120_000, true);

    assert!(ledger.following(day("2026-12-09")).is_empty());
}

#[test]
fn does_not_count_in_the_share_an_income_that_came_and_left_before_the_months_learnt_from() {
    let mut ledger = ledger(
        "2026-09-01",
        "2026-09-30",
        &[("2026-08-30", 100_000), ("2026-09-10", 100_000)],
    );
    ledger.move_out((A, B), day("2026-08-30"), 100_000, false);
    ledger.move_out((A, B), day("2026-09-10"), 100_000, true);

    assert_eq!(ledger.following(day("2026-10-15")), moves(1_000_000, 0));
}

#[test]
fn still_asks_the_first_day_only_for_the_income_no_transfer_of_the_pair_has_gone_by() {
    // Half of September's pay stays, each month; October's came six days ago and nothing has left
    // since.
    let income = [("2026-09-10", 100_000), ("2026-10-09", 100_000)];
    let mut waiting = ledger("2026-09-01", "2026-09-30", &income);
    waiting.move_out((A, B), day("2026-09-10"), 50_000, true);

    assert_eq!(waiting.following(day("2026-10-15")), moves(500_000, 50_000));

    // Once the pair moved its half that day, the other half is there to stay.
    let mut moved = ledger("2026-09-01", "2026-09-30", &income);
    for (date, _) in income {
        moved.move_out((A, B), day(date), 50_000, true);
    }

    assert_eq!(moved.following(day("2026-10-15")), moves(500_000, 0));
}
