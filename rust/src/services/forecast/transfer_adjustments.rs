//! The user's own word on the usual transfers between their accounts, laid over what the history
//! says. Without it, one the user stopped, or now makes from another account, would be projected,
//! warned about and covered with a suggested transfer until three months of history say otherwise.
//!
//! An adjustment is kept under the pair of accounts the history is on, for a range of months, and
//! says one thing: the month's figure (zero stops the transfer), or the accounts it moves between
//! instead. For each month the one that covers it and starts latest counts, a figure and the
//! accounts each on their own. The history is read as before, so an adjustment whose pair it no
//! longer moves does nothing, and the page goes back to the history once its rows are gone.
//!
//! A transfer moved to other accounts keeps all it learnt: its day, its figure, the share of the
//! income it moves on and what it still has to move. One that follows income (see
//! [`income_following`](super::income_following)) takes no figure, since its amount is a share of
//! each income, and keeps the account the income lands in: it can be stopped, or sent elsewhere.
//!
//! [`plan`](super::plan) runs it between the estimates and the income schedule, so the page, the
//! stored alerts, the suggested transfer, `get_forecast` and the cash-flow card agree.

use std::collections::{HashMap, HashSet};

use laravel::str::Uuid;
use laravel::time::civil::Date;

use crate::models::concerns::{BelongsToSpace, SoftDeletes};
use crate::models::{Account, ForecastTransferAdjustment};
use crate::services::forecast::calendar::{month_key, month_start};
use crate::services::forecast::history;
use crate::services::forecast::income_ledger::Pair;
use crate::services::forecast::transfers::{self, TransferEstimate};

/// The user's adjustments by the pair they are kept under, the latest start first.
type ByPair = HashMap<Pair, Vec<ForecastTransferAdjustment>>;

/// The estimates as the user adjusted them.
///
/// # Errors
///
/// Fails when the adjustments, the accounts or the history can't be read.
pub async fn apply(
    user_id: Uuid,
    space_id: Uuid,
    estimates: Vec<TransferEstimate>,
    start: Date,
) -> laravel::Result<Vec<TransferEstimate>> {
    if estimates.is_empty() {
        return Ok(estimates);
    }
    let by_pair = adjustments_by_pair(user_id, space_id).await?;
    if by_pair.is_empty() {
        return Ok(estimates);
    }

    let names = new_account_names(user_id, space_id, &by_pair).await?;
    let mut already = AlreadyMoved {
        month: month_key(start),
        counted: pairs_counted_in(&estimates, &month_key(start)),
        left: if names.is_empty() {
            HashMap::new()
        } else {
            moved_since(user_id, space_id, month_start(start, 0), start).await?
        },
    };

    Ok(estimates
        .into_iter()
        .map(|estimate| {
            let rows = by_pair
                .get(&(estimate.from_account_id, estimate.to_account_id))
                .map_or(&[][..], Vec::as_slice);
            let figure = covering(rows, &estimate.month, false).and_then(|row| row.amount);
            let route = covering(rows, &estimate.month, true).and_then(|row| route_of(&estimate, row, &names));

            match route {
                None => figured(estimate, figure),
                Some(route) => {
                    // The figure first: what already moved counts against what the month really plans.
                    let estimate = figured(moved_to(estimate, route, &names), figure);
                    let paid = already.take(&estimate, route);

                    estimate.paid(paid)
                }
            }
        })
        .collect())
}

async fn adjustments_by_pair(user_id: Uuid, space_id: Uuid) -> laravel::Result<ByPair> {
    let adjustments = ForecastTransferAdjustment::query()
        .filter(ForecastTransferAdjustment::user_id.eq(user_id) & ForecastTransferAdjustment::for_space(space_id))
        .order_by(ForecastTransferAdjustment::starts_on.desc())
        .order_by(ForecastTransferAdjustment::created_at.desc())
        .get()
        .await?;
    let mut by_pair = ByPair::new();
    for adjustment in adjustments {
        by_pair
            .entry((adjustment.from_account_id, adjustment.to_account_id))
            .or_default()
            .push(adjustment);
    }

    Ok(by_pair)
}

/// The names of the accounts the adjustments move a transfer to: the user's own, in the space. One
/// that is gone, or left the space, takes its adjustment with it.
async fn new_account_names(user_id: Uuid, space_id: Uuid, by_pair: &ByPair) -> laravel::Result<HashMap<Uuid, String>> {
    let ids: HashSet<Uuid> = by_pair
        .values()
        .flatten()
        .flat_map(|adjustment| [adjustment.new_from_account_id, adjustment.new_to_account_id])
        .flatten()
        .collect();
    if ids.is_empty() {
        return Ok(HashMap::new());
    }

    Ok(Account::query()
        .filter(
            Account::user_id.eq(user_id)
                & Account::for_space(space_id)
                & Account::not_deleted()
                & Account::id.is_in(ids.into_iter().collect::<Vec<_>>()),
        )
        .get()
        .await?
        .into_iter()
        .map(|account| (account.id, account.name))
        .collect())
}

/// The adjustment that counts for a month, among those that change the accounts or those that set
/// the figure.
fn covering<'a>(
    adjustments: &'a [ForecastTransferAdjustment],
    month: &str,
    accounts: bool,
) -> Option<&'a ForecastTransferAdjustment> {
    adjustments
        .iter()
        .find(|adjustment| adjustment.changes_accounts() == accounts && adjustment.covers(month))
}

/// The accounts an adjustment moves the estimate to, or `None` when it stays where it is.
fn route_of(
    estimate: &TransferEstimate,
    adjustment: &ForecastTransferAdjustment,
    names: &HashMap<Uuid, String>,
) -> Option<Pair> {
    let from = if estimate.follows_income() {
        estimate.from_account_id
    } else {
        adjustment.new_from_account_id?
    };
    let to = adjustment.new_to_account_id?;
    let is_known = (from == estimate.from_account_id || names.contains_key(&from)) && names.contains_key(&to);
    let moves = from != to && (from, to) != (estimate.from_account_id, estimate.to_account_id);

    (is_known && moves).then_some((from, to))
}

fn moved_to(estimate: TransferEstimate, (from, to): Pair, names: &HashMap<Uuid, String>) -> TransferEstimate {
    let from_name = names.get(&from).unwrap_or(&estimate.from_account_name).clone();
    let to_name = names.get(&to).cloned().unwrap_or_default();

    estimate.moved_to((from, to), from_name, to_name)
}

/// The estimate at the user's figure for the month. One that follows income only takes a zero.
fn figured(estimate: TransferEstimate, figure: Option<i64>) -> TransferEstimate {
    match figure {
        Some(amount) if amount <= 0 || !estimate.follows_income() => estimate.set_to(amount.max(0)),
        _ => estimate,
    }
}

/// What already went between two accounts this month and no estimate of theirs counts. Each transfer
/// moved there takes what it has left to move, so the same payment never pays two.
struct AlreadyMoved {
    month: String,
    counted: HashSet<Pair>,
    left: HashMap<Pair, i64>,
}

impl AlreadyMoved {
    fn take(&mut self, estimate: &TransferEstimate, route: Pair) -> i64 {
        if estimate.month != self.month || self.counted.contains(&route) {
            return 0;
        }
        let Some(left) = self.left.get_mut(&route) else {
            return 0;
        };
        let taken = estimate.amount.min(*left);
        *left -= taken;

        taken
    }
}

/// The pairs with an estimate of their own in the month, either way: it already counts what moved
/// between them.
fn pairs_counted_in(estimates: &[TransferEstimate], month: &str) -> HashSet<Pair> {
    estimates
        .iter()
        .filter(|estimate| estimate.month == month)
        .flat_map(|estimate| {
            let (from, to) = (estimate.from_account_id, estimate.to_account_id);
            [(from, to), (to, from)]
        })
        .collect()
}

/// What went from each account to each other one between two days, as the estimates read the
/// history.
async fn moved_since(user_id: Uuid, space_id: Uuid, from: Date, to: Date) -> laravel::Result<HashMap<Pair, i64>> {
    let transactions = history::estimable_transactions(user_id, space_id, from, to).await?;
    let legs = transfers::pair(&transactions);
    let mut moved = HashMap::new();
    for transaction in transactions.iter().filter(|transaction| transaction.amount < 0) {
        if let Some(destination) = legs.get(&transaction.id).and_then(|leg| leg.counterpart_account_id) {
            *moved.entry((transaction.account_id, destination)).or_default() -= transaction.amount;
        }
    }

    Ok(moved)
}
