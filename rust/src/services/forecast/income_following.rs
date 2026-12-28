//! The transfers that follow income: money that leaves an account because income landed in it (a
//! salary moved on to savings the day it is paid, an account every payment passes through). Landed
//! whole on one day at the median of its months, such a transfer can fall before the income it moves
//! and draw a shortfall that never happens.
//!
//! A pair of accounts follows income when, over the complete months the median is taken over, its
//! transfers from the first to the second were income that had just landed in the first, moved on
//! (see [`income_ledger`](super::income_ledger)). Its share is the part of the first account's
//! income that went on to the second over those months. It is then projected as it behaves: each day
//! income lands in the account that share of it moves on (see [`following`](super::following)), so
//! an income that does not come is not swept, and the account stays level.

use std::collections::{HashMap, HashSet};

use laravel::str::Uuid;
use laravel::time::civil::Date;

use crate::enums::{AccountType, ForecastEstimateKind};
use crate::models::Transaction;
use crate::services::forecast::calendar::{month_from_key, month_key, month_start};
use crate::services::forecast::estimates::{CategoryEstimate, side_of};
use crate::services::forecast::following::{self, FollowingTransfer};
use crate::services::forecast::income_ledger::{IncomeLedger, IncomeShare, Pair};
use crate::services::forecast::occurrences::Occurrence;
use crate::services::forecast::projector::ProjectionInput;
use crate::services::forecast::transfers::{Landing, TransferEstimate, TransferLeg};

/// Whether a transfer into an account of this type is owed, whatever the income.
#[must_use]
pub const fn is_owed_to(destination: AccountType) -> bool {
    matches!(destination, AccountType::CreditCard | AccountType::Loan)
}

/// The pairs whose transfers follow income. `history` is every transaction from twice
/// `MAX_DAYS_AFTER_INCOME` days before the months learnt from up to `start`, oldest first, so no
/// income is moved twice; only the transfers the median is learnt from (`teaching`) teach what a
/// pair does.
#[must_use]
pub fn pairs(
    history: &[Transaction],
    legs: &HashMap<Uuid, TransferLeg>,
    teaching: &HashSet<Uuid>,
    (from, to): (Date, Date),
    start: Date,
) -> HashMap<Pair, IncomeShare> {
    let mut ledger = IncomeLedger::new(from, to);

    for transaction in history.iter().filter(|row| is_income(row, legs)) {
        ledger.land(transaction.account_id, transaction.transaction_date, transaction.amount);
    }
    for transaction in history.iter().filter(|row| row.amount < 0) {
        if let Some(destination) = legs.get(&transaction.id).and_then(|leg| leg.counterpart_account_id) {
            ledger.move_out(
                (transaction.account_id, destination),
                transaction.transaction_date,
                -transaction.amount,
                teaching.contains(&transaction.id),
            );
        }
    }

    ledger.following(start)
}

fn is_income(transaction: &Transaction, legs: &HashMap<Uuid, TransferLeg>) -> bool {
    transaction.amount > 0
        && side_of(transaction) == Some(ForecastEstimateKind::Income)
        && !legs.get(&transaction.id).is_some_and(TransferLeg::is_internal)
}

/// Consecutive months one following transfer moves in.
struct Run {
    transfer: FollowingTransfer,
    from: String,
    until: String,
}

/// The transfers that follow income, as both engines work them out: one for each run of months it
/// moves in, bounded only where the run does not reach the first or the last month projected.
#[must_use]
pub fn definitions<'a>(
    transfers: impl IntoIterator<Item = &'a TransferEstimate>,
    start: Date,
    horizon_months: i32,
) -> Vec<FollowingTransfer> {
    let first = month_key(start);
    let last = month_key(month_start(start, horizon_months - 1));
    let mut by_item: Vec<(String, Vec<Run>)> = Vec::new();

    for estimate in transfers {
        let Some(transfer) = estimate.following() else {
            continue;
        };
        let position = by_item
            .iter()
            .position(|(item_id, _)| *item_id == transfer.item_id)
            .unwrap_or_else(|| {
                by_item.push((transfer.item_id.clone(), Vec::new()));
                by_item.len() - 1
            });
        let runs = &mut by_item[position].1;

        match runs.last_mut() {
            Some(run) if next_month(&run.until) == estimate.month => run.until.clone_from(&estimate.month),
            _ => runs.push(Run {
                transfer,
                from: estimate.month.clone(),
                until: estimate.month.clone(),
            }),
        }
    }

    by_item
        .into_iter()
        .flat_map(|(_, runs)| runs)
        .map(|run| FollowingTransfer {
            from_month: (run.from != first).then_some(run.from),
            until_month: (run.until != last).then_some(run.until),
            ..run.transfer
        })
        .collect()
}

fn next_month(month: &str) -> String {
    month_key(month_start(month_from_key(month), 1))
}

/// The transfers with the ones that follow income moved onto the days their account's income lands.
/// One the month's income leaves nothing for, and that moved nothing yet, is dropped, unless the
/// user adjusted it: its row then stays on the page, where the adjustment can be undone.
///
/// `estimates` and `occurrences` are those of every account the forecast includes.
#[must_use]
pub fn schedule(
    transfers: &[TransferEstimate],
    estimates: &[CategoryEstimate],
    occurrences: &[Occurrence],
    start: Date,
    horizon_months: i32,
) -> Vec<TransferEstimate> {
    let following_transfers = definitions(transfers, start, horizon_months);
    if following_transfers.is_empty() {
        return transfers.to_vec();
    }

    let input = ProjectionInput {
        accounts: Vec::new(),
        occurrences: occurrences.to_vec(),
        estimates: estimates.iter().map(CategoryEstimate::to_monthly_estimate).collect(),
        start_date: start,
        horizon_months,
        following_transfers,
    };
    let mut landings: HashMap<(String, String), Vec<Landing>> = HashMap::new();
    let derived = following::derive(&input);
    for occurrence in derived
        .occurrences
        .iter()
        .filter(|occurrence| occurrence.follows_income)
    {
        landings
            .entry((occurrence.item_id.clone(), month_key(occurrence.date)))
            .or_default()
            .push(Landing {
                date: occurrence.date,
                amount: -occurrence.amount,
            });
    }

    transfers
        .iter()
        .map(|transfer| {
            if transfer.following().is_none() {
                return transfer.clone();
            }
            let landed = landings.get(&(transfer.key(), transfer.month.clone()));

            transfer.clone().landing_on(landed.cloned().unwrap_or_default())
        })
        .filter(|transfer| transfer.amount > 0 || transfer.moved > 0 || transfer.adjusted)
        .collect()
}
