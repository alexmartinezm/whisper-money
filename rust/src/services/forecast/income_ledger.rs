//! Matches what left an account against the income that had just landed in it, to learn which
//! transfers follow income: every income is landed first, then each transfer out takes what the
//! days up to it still hold, each unit of income once.
//!
//! A transfer reaches the income of the `DAYS_AFTER_INCOME` days up to it. When it moves some of
//! that on, it also reaches, up to `MAX_DAYS_AFTER_INCOME` days back, the income that waited for
//! it: a day's income no transfer of its pair has gone by since, and only whole. So an income that
//! waits for the next one and leaves with it was moved on too, while what a transfer left behind was
//! left to stay, and a transfer that leaves some days after a pay with no income of its own days is
//! a standing order, not that pay being moved on.
//!
//! It learns from the complete months `from` to `to`. A transfer on the first days after `to` counts
//! only for the income of those months it took, and income from the last days before `from` only for
//! the transfers of those months it paid for. Later transfers and income teach nothing, but are
//! matched too, which tells what an income of the last days still has to see move.

use std::collections::{BTreeMap, HashMap};

use laravel::str::Uuid;
use laravel::time::ToSpan;
use laravel::time::civil::Date;

use crate::services::forecast::calendar::{month_key, next_day, previous_day};
use crate::services::forecast::following::share_of;

pub const DAYS_AFTER_INCOME: i64 = 3;

/// How long an income may wait and still be income moved on, by the transfer of its pair that moves
/// on a later one.
pub const MAX_DAYS_AFTER_INCOME: i64 = 10;

const MILLION: i64 = 1_000_000;

/// Two accounts, from first.
pub type Pair = (Uuid, Uuid);

/// The share of its account's income a transfer moves on, in millionths, and what it still has to
/// move of the income of the last days.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub struct IncomeShare {
    pub share_ppm: i64,
    pub pending: i64,
}

#[derive(Default)]
struct AccountIncome {
    landed: BTreeMap<Date, i64>,
    /// What is still there to take.
    left: BTreeMap<Date, i64>,
    /// What it received over the months learnt from.
    received: i64,
}

/// What a pair moved in one of the months learnt from, and how much of it was income just landed.
#[derive(Default)]
struct MonthMoved {
    moved: i64,
    covered: i64,
}

#[derive(Default)]
struct PairMoves {
    by_month: BTreeMap<String, MonthMoved>,
    /// What it took of the months' income in the first days after them.
    covered_late: i64,
    last_moved: Option<Date>,
    /// What it took, by the day the income landed.
    taken: HashMap<Date, i64>,
}

pub struct IncomeLedger {
    from: Date,
    to: Date,
    accounts: HashMap<Uuid, AccountIncome>,
    pairs: HashMap<Pair, PairMoves>,
    /// The pairs with a month learnt from, in the order first seen.
    learnt: Vec<Pair>,
}

impl IncomeLedger {
    #[must_use]
    pub fn new(from: Date, to: Date) -> Self {
        Self {
            from,
            to,
            accounts: HashMap::new(),
            pairs: HashMap::new(),
            learnt: Vec::new(),
        }
    }

    pub fn land(&mut self, account_id: Uuid, date: Date, amount: i64) {
        let account = self.accounts.entry(account_id).or_default();
        *account.landed.entry(date).or_default() += amount;
        *account.left.entry(date).or_default() += amount;
        if (self.from..=self.to).contains(&date) {
            account.received += amount;
        }
    }

    /// A transfer out, after every income was landed and in date order. It always takes the income
    /// it moved; only one that `teaches` counts for what the pair is learnt from.
    pub fn move_out(&mut self, pair: Pair, date: Date, amount: i64, teaches: bool) {
        let moves = self.pairs.entry(pair).or_default();
        let covered = self
            .accounts
            .get_mut(&pair.0)
            .map_or(0, |account| take(account, moves, (self.from, self.to), date, amount));
        moves.last_moved = Some(date);

        if !teaches || date < self.from {
            return;
        }
        if date > self.to {
            moves.covered_late += covered;
            return;
        }

        if moves.by_month.is_empty() {
            self.learnt.push(pair);
        }
        let month = moves.by_month.entry(month_key(date)).or_default();
        month.moved += amount;
        month.covered += covered;
    }

    /// The pairs whose transfers were income just landed, moved on, as of `start`.
    #[must_use]
    pub fn following(mut self, start: Date) -> HashMap<Pair, IncomeShare> {
        let mut following = HashMap::new();

        for pair in &self.learnt {
            let moves = &self.pairs[pair];
            let covered = moves.by_month.values().map(|month| month.covered).sum::<i64>() + moves.covered_late;
            if covered == 0 || usual_excess(moves) != 0 {
                continue;
            }
            let Some(account) = self.accounts.get_mut(&pair.0) else {
                continue;
            };

            let share_ppm = millionths(covered, account.received);
            let pending = pending(account, moves, share_ppm, start);
            following.insert(*pair, IncomeShare { share_ppm, pending });
        }

        following
    }
}

/// The first day whose income a transfer of the pair on `date` may reach: `DAYS_AFTER_INCOME` days
/// back whatever happened, and up to `MAX_DAYS_AFTER_INCOME` as far as the day after the pair's
/// transfer before it.
fn earliest(moves: &PairMoves, date: Date) -> Date {
    let furthest = days_before(date, MAX_DAYS_AFTER_INCOME);
    let unseen = moves.last_moved.map_or(furthest, next_day);

    days_before(date, DAYS_AFTER_INCOME).min(furthest.max(unseen))
}

fn days_before(date: Date, days: i64) -> Date {
    date.saturating_sub(days.days())
}

/// Takes up to `amount` from the income a transfer on `date` reaches. Returns how much of it was
/// income of the months learnt from (or that they moved, from the days before them).
fn take(account: &mut AccountIncome, moves: &mut PairMoves, (from, to): (Date, Date), date: Date, amount: i64) -> i64 {
    let recent = days_before(date, DAYS_AFTER_INCOME);
    let mut taken = take_between(&mut account.left, (recent, date), amount, false);

    if !taken.is_empty() {
        let left = amount - taken.iter().map(|(_, part)| part).sum::<i64>();
        let waited = (earliest(moves, date), previous_day(recent));
        taken.extend(take_between(&mut account.left, waited, left, true));
    }

    let mut learnt = 0;
    for (day, part) in taken {
        *moves.taken.entry(day).or_default() += part;
        if day < from && date >= from {
            account.received += part;
        }
        if day <= to {
            learnt += part;
        }
    }

    learnt
}

/// Takes up to `amount` from what landed from the first to the last day and is still there, the
/// oldest first; with `whole`, a day's income only when all that is left of it fits.
fn take_between(
    left: &mut BTreeMap<Date, i64>,
    (first, last): (Date, Date),
    mut amount: i64,
    whole: bool,
) -> Vec<(Date, i64)> {
    let mut taken = Vec::new();
    if first > last {
        return taken;
    }

    for (day, left) in left.range_mut(first..=last) {
        let part = amount.min(*left);
        if part == 0 || (whole && part < *left) {
            continue;
        }

        *left -= part;
        amount -= part;
        taken.push((*day, part));
    }

    taken
}

/// What the pair's transfers took beyond the income just landed in the middle one of the months it
/// moved something, the higher of the two middle ones when they are even. Zero says the pair
/// follows income: one month out of three that took more is left out, as a median leaves it out.
/// Taking more as a habit is not income being moved on, and may well cause a shortfall.
fn usual_excess(moves: &PairMoves) -> i64 {
    let mut excess: Vec<i64> = moves
        .by_month
        .values()
        .map(|month| month.moved - month.covered)
        .collect();
    excess.sort_unstable();

    excess.get(excess.len() / 2).copied().unwrap_or(0)
}

/// A part of a whole in millionths, at most a million. Both are scaled down first when the product
/// would overflow.
fn millionths(part: i64, whole: i64) -> i64 {
    let scale = whole / (i64::MAX / MILLION) + 1;

    (part / scale * MILLION / (whole / scale).max(1)).min(MILLION)
}

/// What the pair has not moved yet of its share of the income a transfer of it on `start` would
/// reach, as far as that income is still there: what another pair took is gone.
fn pending(account: &mut AccountIncome, moves: &PairMoves, share_ppm: i64, start: Date) -> i64 {
    let mut pending = 0;

    for (day, amount) in account.landed.range(earliest(moves, start)..=start) {
        let left = account.left.entry(*day).or_default();
        let moved = moves.taken.get(day).copied().unwrap_or(0);
        let part = (share_of(*amount, share_ppm) - moved).max(0).min(*left);
        *left -= part;
        pending += part;
    }

    pending
}
