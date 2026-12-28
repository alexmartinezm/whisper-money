//! The transfers between a user's own accounts: finding them, and estimating what the user usually
//! moves each month between two accounts.

use std::collections::{BTreeMap, HashMap, HashSet};

use laravel::str::Uuid;
use laravel::time::ToSpan;
use laravel::time::civil::Date;

use crate::enums::{AccountType, CategoryType};
use crate::models::concerns::SoftDeletes;
use crate::models::{Account, Transaction};
use crate::services::forecast::calendar::{month_key, month_start, previous_day};
use crate::services::forecast::following::FollowingTransfer;
use crate::services::forecast::income_following;
use crate::services::forecast::income_ledger::{IncomeShare, MAX_DAYS_AFTER_INCOME, Pair};
use crate::services::forecast::occurrences::Occurrence;
use crate::services::forecast::timing::{self, ByMonthAndDay};
use crate::services::forecast::{MEDIAN_MONTHS, history, past_months_since};

/// One side of a transfer. Without a counterpart only this leg is in the app (its category says it
/// is a transfer, a saving or an investment).
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub struct TransferLeg {
    pub counterpart_transaction_id: Option<Uuid>,
    pub counterpart_account_id: Option<Uuid>,
}

impl TransferLeg {
    /// Whether the money moved between two of the user's accounts in the app.
    #[must_use]
    pub const fn is_internal(&self) -> bool {
        self.counterpart_account_id.is_some()
    }
}

const MAX_DAYS_APART: i32 = 2;
const MAX_DAYS_APART_FOR_CARDS: i32 = 5;

/// The transfers among the transactions, by transaction id. Two legs pair when money leaves one of
/// their accounts and the same amount, in the same currency, lands in another within two days
/// (five with a credit card); the closest in time wins. A leg filed as an expense or an income
/// never pairs; one filed as a transfer, a saving or an investment is a transfer without a
/// counterpart when nothing pairs it.
#[must_use]
pub fn pair(transactions: &[Transaction]) -> HashMap<Uuid, TransferLeg> {
    let mut incoming_by_amount: HashMap<(String, i64), Vec<&Transaction>> = HashMap::new();
    for transaction in transactions.iter().filter(|row| row.amount > 0 && can_pair(row)) {
        incoming_by_amount
            .entry((transaction.currency_code.to_uppercase(), transaction.amount))
            .or_default()
            .push(transaction);
    }

    let mut legs = HashMap::new();
    for outgoing in transactions.iter().filter(|row| row.amount < 0 && can_pair(row)) {
        let candidates = incoming_by_amount
            .get(&(outgoing.currency_code.to_uppercase(), -outgoing.amount))
            .map_or(&[][..], Vec::as_slice);
        if let Some(incoming) = closest_counterpart(outgoing, candidates, &legs) {
            legs.insert(outgoing.id, leg(Some(incoming)));
            legs.insert(incoming.id, leg(Some(outgoing)));
        }
    }

    for transaction in transactions {
        if !legs.contains_key(&transaction.id) && has_transfer_category(transaction) {
            legs.insert(transaction.id, leg(None));
        }
    }

    legs
}

fn leg(counterpart: Option<&Transaction>) -> TransferLeg {
    TransferLeg {
        counterpart_transaction_id: counterpart.map(|row| row.id),
        counterpart_account_id: counterpart.map(|row| row.account_id),
    }
}

fn closest_counterpart<'a>(
    outgoing: &Transaction,
    candidates: &[&'a Transaction],
    legs: &HashMap<Uuid, TransferLeg>,
) -> Option<&'a Transaction> {
    let mut closest = None;
    let mut closest_days = i32::MAX;

    for incoming in candidates {
        let days = (incoming.transaction_date - outgoing.transaction_date).get_days().abs();
        if days < closest_days
            && days <= max_days_apart(outgoing, incoming)
            && incoming.account_id != outgoing.account_id
            && !legs.contains_key(&incoming.id)
        {
            closest = Some(*incoming);
            closest_days = days;
        }
    }

    closest
}

fn can_pair(transaction: &Transaction) -> bool {
    !matches!(
        transaction.category_type(),
        Some(CategoryType::Expense | CategoryType::Income)
    )
}

fn has_transfer_category(transaction: &Transaction) -> bool {
    matches!(
        transaction.category_type(),
        Some(CategoryType::Transfer | CategoryType::Savings | CategoryType::Investment)
    )
}

fn max_days_apart(outgoing: &Transaction, incoming: &Transaction) -> i32 {
    let is_card = |row: &Transaction| {
        row.account
            .try_loaded()
            .is_some_and(|account| !account.is_deleted() && account.r#type == AccountType::CreditCard)
    };

    if is_card(outgoing) || is_card(incoming) {
        MAX_DAYS_APART_FOR_CARDS
    } else {
        MAX_DAYS_APART
    }
}

/// What the user usually moves from one of their accounts to another in a `Y-m` month, in positive
/// minor units. In the start month `amount` is what is left after what already moved (`moved`);
/// `planned` is the month's whole figure. It lands on `date`.
///
/// One that follows income moves on `income_share_ppm` millionths of the income landing in its
/// account, on the days of `landings` instead of whole on `date`; `income_pending` is what it still
/// has to move of income already received (see [`income_following`]).
#[derive(Clone, Debug, PartialEq, Eq)]
pub struct TransferEstimate {
    pub from_account_id: Uuid,
    pub to_account_id: Uuid,
    pub from_account_name: String,
    pub to_account_name: String,
    pub month: String,
    pub amount: i64,
    pub planned: i64,
    pub moved: i64,
    pub date: Date,
    pub income_share_ppm: Option<i64>,
    pub income_pending: i64,
    pub landings: Vec<Landing>,
    pub adjusted: bool,
    pub stopped: bool,
    /// The accounts its history is on, once the user moved it to others.
    pub learnt_between: Option<Pair>,
    /// The part of `moved` that went between the accounts the user moved it to.
    pub counted_after_move: i64,
}

#[derive(Default)]
pub struct UsualTransfers {
    pub estimates: Vec<TransferEstimate>,
    pub moved_this_month: HashMap<Pair, i64>,
}

#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub struct Landing {
    pub date: Date,
    pub amount: i64,
}

impl TransferEstimate {
    /// The id its occurrences carry instead of a line's, the same every month. One moved to other
    /// accounts also names the pair it was learnt on, so it stays a row of its own next to what those
    /// accounts already move.
    #[must_use]
    pub fn key(&self) -> String {
        let key = format!("transfer-estimate:{}:{}", self.from_account_id, self.to_account_id);

        match self.learnt_between {
            None => key,
            Some((from, to)) => format!("{key}:{from}:{to}"),
        }
    }

    #[must_use]
    pub fn learnt_pair(&self) -> Pair {
        self.learnt_between
            .unwrap_or((self.from_account_id, self.to_account_id))
    }

    /// Whether it leaves its account as income lands in it, a month the user stopped included.
    #[must_use]
    pub const fn follows_income(&self) -> bool {
        self.income_share_ppm.is_some()
    }

    /// The transfer as both engines work it out from the income, or `None` when it does not follow
    /// income or the user stopped it this month.
    #[must_use]
    pub fn following(&self) -> Option<FollowingTransfer> {
        let share_ppm = self.income_share_ppm.filter(|_| !self.stopped)?;

        Some(FollowingTransfer {
            item_id: self.key(),
            account_id: self.from_account_id.to_string(),
            destination_account_id: self.to_account_id.to_string(),
            share_ppm,
            pending: self.income_pending,
            from_month: None,
            until_month: None,
        })
    }

    #[must_use]
    pub fn set_to(self, planned: i64) -> Self {
        Self {
            amount: (planned - self.moved).max(0),
            planned,
            adjusted: true,
            stopped: planned == 0,
            ..self
        }
    }

    #[must_use]
    pub fn moved_to(self, (from, to): Pair, from_name: String, to_name: String) -> Self {
        Self {
            learnt_between: Some(self.learnt_pair()),
            from_account_id: from,
            to_account_id: to,
            from_account_name: from_name,
            to_account_name: to_name,
            adjusted: true,
            ..self
        }
    }

    #[must_use]
    pub fn paid(self, already_moved: i64) -> Self {
        Self {
            amount: (self.amount - already_moved).max(0),
            moved: self.moved + already_moved,
            counted_after_move: self.counted_after_move + already_moved,
            ..self
        }
    }

    /// The estimate moving only what its landings move, from the first of them on.
    #[must_use]
    pub fn landing_on(self, landings: Vec<Landing>) -> Self {
        let amount = landings.iter().map(|landing| landing.amount).sum();

        Self {
            amount,
            planned: self.moved + amount,
            date: landings.first().map_or(self.date, |landing| landing.date),
            landings,
            ..self
        }
    }

    #[must_use]
    pub fn touches(&self, account_id: Uuid) -> bool {
        self.from_account_id == account_id || self.to_account_id == account_id
    }

    /// "Payroll → Daily".
    #[must_use]
    pub fn label(&self) -> String {
        format!("{} → {}", self.from_account_name, self.to_account_name)
    }

    /// The transfer as the projector moves it, or `None` when nothing is left this month.
    #[must_use]
    pub fn to_occurrence(&self) -> Option<Occurrence> {
        (self.amount > 0).then(|| self.occurrence_on(self.date, self.amount))
    }

    /// The transfer as the projector moves it: one occurrence per landing, or the whole of it on
    /// its usual day without any.
    #[must_use]
    pub fn to_occurrences(&self) -> Vec<Occurrence> {
        if self.landings.is_empty() {
            return self.to_occurrence().into_iter().collect();
        }

        self.landings
            .iter()
            .map(|landing| self.occurrence_on(landing.date, landing.amount))
            .collect()
    }

    fn occurrence_on(&self, date: Date, amount: i64) -> Occurrence {
        Occurrence {
            item_id: self.key(),
            account_id: self.from_account_id.to_string(),
            destination_account_id: Some(self.to_account_id.to_string()),
            date,
            occurrence_date: date,
            amount: -amount,
            follows_income: self.follows_income(),
        }
    }
}

/// The usual transfers between the space's accounts, at least one of them included, over the
/// horizon. Each pair of accounts nets what went one way against what came back each month; the
/// figure is the median of the three complete months before the start (since both accounts' first
/// transaction) and goes the way the median says. It lands whole on its usual day, clamped to the
/// month and, in the start month, to the days left.
///
/// A pair whose transfers follow income carries the share of the income it moves on. Its two ways
/// are not netted: a share of the income can't say what comes back, so that is an estimate of its
/// own, at its own median and on its own usual day.
///
/// # Errors
///
/// Fails when the history or the accounts can't be read.
pub async fn estimate(
    user_id: Uuid,
    space_id: Uuid,
    included: &[Account],
    start: Date,
    horizon_months: i32,
) -> laravel::Result<UsualTransfers> {
    let transactions =
        history::estimable_transactions(user_id, space_id, month_start(start, -MEDIAN_MONTHS), start).await?;
    let included: HashSet<Uuid> = included.iter().map(|account| account.id).collect();
    let movements = movements(&transactions, &included);
    let mut moves = moves_by_pair(&movements, &HashMap::new());
    if moves.is_empty() {
        return Ok(UsualTransfers::default());
    }

    let mut account_ids: Vec<Uuid> = Vec::new();
    for (from, to) in moves.iter().map(|(pair, _)| *pair) {
        for id in [from, to] {
            if !account_ids.contains(&id) {
                account_ids.push(id);
            }
        }
    }
    let first_dates = history::first_transaction_dates(user_id, &account_ids).await?;
    let accounts: HashMap<Uuid, Account> = Account::query()
        .filter(Account::user_id.eq(user_id) & Account::id.is_in(account_ids) & Account::not_deleted())
        .get()
        .await?
        .into_iter()
        .map(|account| (account.id, account))
        .collect();
    let past_months = |(from, to): Pair| {
        let first_date = |id: Uuid| first_dates.get(&id).copied().unwrap_or(start);

        past_months_since(start, first_date(from).max(first_date(to)))
    };

    let mut following = following_pairs(user_id, space_id, &transactions, &included, &accounts, start).await?;
    if !following.is_empty() {
        // A way that moved in too few months has no median to carry its share: that pair stays netted.
        let apart: HashMap<Pair, ByMonthAndDay> = moves_by_pair(&movements, &following).into_iter().collect();
        following.retain(|pair, _| {
            apart
                .get(pair)
                .is_some_and(|days| median(days, &past_months(*pair)) > 0)
        });
        moves = moves_by_pair(&movements, &following);
    }
    let mut estimates = Vec::new();

    for ((mut from, mut to), mut by_month_and_day) in moves {
        let past_months = past_months((from, to));
        let mut median = median(&by_month_and_day, &past_months);

        if median < 0 {
            (from, to, median) = (to, from, -median);
            for days in by_month_and_day.values_mut() {
                for (_, amount) in days.iter_mut() {
                    *amount = -*amount;
                }
            }
        }

        if median > 0 {
            let moved = by_month_and_day.get(&month_key(start)).map_or(0, timing::total).max(0);
            let day = timing::income_day(&by_month_and_day, &past_months).unwrap_or(1);
            let name = |id: Uuid| {
                accounts
                    .get(&id)
                    .map(|account| account.name.clone())
                    .unwrap_or_default()
            };
            let (from_name, to_name) = (name(from), name(to));
            let income = following.get(&(from, to));

            for offset in 0..horizon_months {
                let month_first = if offset == 0 { start } else { month_start(start, offset) };
                let already_moved = if offset == 0 { moved } else { 0 };
                let amount = (median - already_moved).max(0);
                if amount > 0 || already_moved > 0 {
                    estimates.push(TransferEstimate {
                        from_account_id: from,
                        to_account_id: to,
                        from_account_name: from_name.clone(),
                        to_account_name: to_name.clone(),
                        month: month_key(month_first),
                        amount,
                        planned: median,
                        moved: already_moved,
                        date: clamped_day(month_first, day),
                        income_share_ppm: income.map(|income| income.share_ppm),
                        income_pending: income.map_or(0, |income| income.pending),
                        landings: Vec::new(),
                        adjusted: false,
                        stopped: false,
                        learnt_between: None,
                        counted_after_move: 0,
                    });
                }
            }
        }
    }

    let month_begins = transactions.partition_point(|row| row.transaction_date < month_start(start, 0));

    Ok(UsualTransfers {
        estimates,
        moved_this_month: moved_by_pair(&transactions[month_begins..]),
    })
}

fn moved_by_pair(transactions: &[Transaction]) -> HashMap<Pair, i64> {
    let legs = pair(transactions);
    let mut moved = HashMap::new();
    for transaction in transactions.iter().filter(|transaction| transaction.amount < 0) {
        if let Some(destination) = legs.get(&transaction.id).and_then(|leg| leg.counterpart_account_id) {
            *moved.entry((transaction.account_id, destination)).or_default() -= transaction.amount;
        }
    }

    moved
}

/// The pairs whose transfers follow income, learnt from the complete months before the start and
/// read against every income up to it, what paid a line the user made included. The history starts
/// twice as far back as a transfer reaches, so one of the days before the months finds its own
/// income and takes none that a transfer of the months moved. Only a pair leaving an account the
/// forecast includes counts, since it then moves with that account's projected income, and never
/// one that pays a card or a loan.
async fn following_pairs(
    user_id: Uuid,
    space_id: Uuid,
    teaching: &[Transaction],
    included: &HashSet<Uuid>,
    accounts: &HashMap<Uuid, Account>,
    start: Date,
) -> laravel::Result<HashMap<Pair, IncomeShare>> {
    let from = month_start(start, -MEDIAN_MONTHS);
    let to = previous_day(month_start(start, 0));
    let since = from.saturating_sub((2 * MAX_DAYS_AFTER_INCOME).days());
    let history = history::transactions(user_id, space_id, since, start, None).await?;
    let teaching: HashSet<Uuid> = teaching.iter().map(|transaction| transaction.id).collect();
    let mut following = income_following::pairs(&history, &pair(&history), &teaching, (from, to), start);
    following.retain(|(source, destination), _| {
        let is_owed = accounts
            .get(destination)
            .is_some_and(|account| income_following::is_owed_to(account.r#type));

        included.contains(source) && !is_owed
    });

    Ok(following)
}

/// The day in the month that starts on `first`, clamped to its last day and to `first`.
fn clamped_day(first: Date, day: i64) -> Date {
    let day = day.min(i64::from(first.days_in_month())).max(i64::from(first.day()));

    first
        .with()
        .day(i8::try_from(day).expect("a day of the month"))
        .build()
        .expect("a day of the month")
}

/// Money that went from one account to another.
struct Movement {
    from: Uuid,
    to: Uuid,
    date: Date,
    amount: i64,
}

/// What moved between two accounts, at least one of them included.
fn movements(transactions: &[Transaction], included: &HashSet<Uuid>) -> Vec<Movement> {
    let legs = pair(transactions);

    transactions
        .iter()
        .filter(|transaction| transaction.amount < 0)
        .filter_map(|transaction| {
            let from = transaction.account_id;
            let to = legs.get(&transaction.id)?.counterpart_account_id?;

            (included.contains(&from) || included.contains(&to)).then_some(Movement {
                from,
                to,
                date: transaction.transaction_date,
                amount: -transaction.amount,
            })
        })
        .collect()
}

/// What moved between each pair of accounts by month and day, in the order the pairs were first
/// seen. A pair is its two ids in string order, and an amount is positive when it went from the
/// first to the second. Two accounts with a way that follows income are two pairs, one each way.
fn moves_by_pair(movements: &[Movement], following: &HashMap<Pair, IncomeShare>) -> Vec<(Pair, ByMonthAndDay)> {
    let mut moves: Vec<(Pair, ByMonthAndDay)> = Vec::new();

    for Movement { from, to, date, amount } in movements {
        let (there, back) = ((*from, *to), (*to, *from));
        let forward =
            from.to_string() < to.to_string() || following.contains_key(&there) || following.contains_key(&back);
        let key = if forward { there } else { back };
        let position = moves.iter().position(|(pair, _)| *pair == key).unwrap_or_else(|| {
            moves.push((key, BTreeMap::new()));
            moves.len() - 1
        });
        timing::add(
            moves[position].1.entry(month_key(*date)).or_default(),
            date.day(),
            if forward { *amount } else { -amount },
        );
    }

    moves
}

/// The median of what each month netted, a month without a transfer counting as zero.
fn median(by_month_and_day: &ByMonthAndDay, past_months: &[String]) -> i64 {
    let totals: Vec<i64> = past_months
        .iter()
        .map(|month| by_month_and_day.get(month).map_or(0, timing::total))
        .collect();

    super::median_of(totals)
}
