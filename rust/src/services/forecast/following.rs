//! The transfers that follow income, worked out from the income of the projection input itself.
//! Each day income lands in a transfer's account, its share of that day's income moves on, and on
//! the start date what it still had to move of income already received. The income is that of the
//! account's lines and of its income estimates, each on the day the projector lands it; an estimate
//! without a day is spread over the month, so it counts on the month's last day, when all of it has
//! landed. Several transfers out of one account never move more than landed.
//!
//! The occurrences already in the input for those transfers are replaced, so working out its own
//! result again changes nothing, and an edit of the income moves what follows it. The page's client
//! engine (`resources/js/lib/forecast/following.ts`) does the same, and
//! `tests/Fixtures/forecast-following-parity.json` keeps the two in step.

use std::borrow::Cow;
use std::collections::{BTreeMap, HashMap, HashSet};

use laravel::time::civil::Date;
use serde::{Deserialize, Serialize};

use crate::services::forecast::calendar::{month_from_key, month_key};
use crate::services::forecast::occurrences::Occurrence;
use crate::services::forecast::projector::{MonthlyEstimate, ProjectionInput};

const MILLION: i64 = 1_000_000;

/// A transfer that follows income: each day income lands in `account_id`, `share_ppm` millionths of
/// it move on to `destination_account_id`, as occurrences of `item_id`. `pending` is what it still
/// has to move, on the start date, of income that already landed. `from_month` and `until_month`
/// (`Y-m`, both inclusive) bound the months it moves in, and are only sent when set.
#[derive(Clone, Debug, PartialEq, Eq, Serialize, Deserialize)]
#[serde(rename_all = "camelCase")]
pub struct FollowingTransfer {
    pub item_id: String,
    pub account_id: String,
    pub destination_account_id: String,
    pub share_ppm: i64,
    #[serde(default)]
    pub pending: i64,
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub from_month: Option<String>,
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub until_month: Option<String>,
}

impl FollowingTransfer {
    fn moves_in(&self, month: &str) -> bool {
        self.from_month.as_deref().is_none_or(|from| month >= from)
            && self.until_month.as_deref().is_none_or(|until| month <= until)
    }
}

/// A share of an amount, in whole minor units. Split so that no product passes 2^53, which keeps
/// the client engine exact on the largest amounts the forecast takes.
#[must_use]
pub const fn share_of(amount: i64, share_ppm: i64) -> i64 {
    amount / MILLION * share_ppm + (amount % MILLION) * share_ppm / MILLION
}

/// What [`derive`] works out.
pub struct Derived<'a> {
    /// The input's occurrences, with those of its following transfers worked out again.
    pub occurrences: Cow<'a, [Occurrence]>,
    /// The estimated income those transfers moved on, by account id, then `Y-m` month.
    pub estimated: HashMap<String, HashMap<String, i64>>,
}

/// The income landing in an account on one day.
#[derive(Clone, Copy, Default)]
struct Landed {
    lines: i64,
    estimates: i64,
}

type LandedByDay = BTreeMap<Date, Landed>;

/// The input's occurrences with its following transfers worked out from its income.
#[must_use]
pub fn derive(input: &ProjectionInput) -> Derived<'_> {
    if input.following_transfers.is_empty() {
        return Derived {
            occurrences: Cow::Borrowed(&input.occurrences),
            estimated: HashMap::new(),
        };
    }

    let mut by_source: Vec<(&str, Vec<&FollowingTransfer>)> = Vec::new();
    for transfer in &input.following_transfers {
        match by_source.iter_mut().find(|(source, _)| *source == transfer.account_id) {
            Some((_, transfers)) => transfers.push(transfer),
            None => by_source.push((&transfer.account_id, vec![transfer])),
        }
    }

    let ids: HashSet<&str> = input
        .following_transfers
        .iter()
        .map(|transfer| transfer.item_id.as_str())
        .collect();
    let mut occurrences: Vec<Occurrence> = input
        .occurrences
        .iter()
        .filter(|occurrence| !(occurrence.follows_income && ids.contains(occurrence.item_id.as_str())))
        .cloned()
        .collect();
    let mut income = income_by_day(input, &occurrences, by_source.iter().map(|(source, _)| *source));
    let mut estimated = HashMap::new();

    for (source, transfers) in by_source {
        let mut days = income.remove(source).unwrap_or_default();
        days.entry(input.start_date).or_default();
        let by_month: &mut HashMap<String, i64> = estimated.entry(source.to_owned()).or_default();

        for (date, landed) in days {
            *by_month.entry(month_key(date)).or_default() +=
                move_on(&transfers, date, landed, date == input.start_date, &mut occurrences);
        }
    }

    Derived {
        occurrences: Cow::Owned(occurrences),
        estimated,
    }
}

/// The income landing in each of the accounts the following transfers leave.
fn income_by_day<'a>(
    input: &ProjectionInput,
    occurrences: &[Occurrence],
    sources: impl Iterator<Item = &'a str>,
) -> HashMap<&'a str, LandedByDay> {
    let mut income: HashMap<&str, LandedByDay> = sources.map(|source| (source, LandedByDay::new())).collect();

    for occurrence in occurrences {
        if !occurrence.is_transfer()
            && occurrence.amount > 0
            && let Some(days) = income.get_mut(occurrence.account_id.as_str())
        {
            days.entry(occurrence.date).or_default().lines += occurrence.amount;
        }
    }
    for estimate in &input.estimates {
        if estimate.is_income()
            && estimate.amount > 0
            && let Some(days) = income.get_mut(estimate.account_id.as_str())
        {
            days.entry(landing_date(estimate, input.start_date))
                .or_default()
                .estimates += estimate.amount;
        }
    }

    income
}

/// The day an income estimate lands, where the projector puts it.
fn landing_date(estimate: &MonthlyEstimate, start: Date) -> Date {
    let first = if estimate.month == month_key(start) {
        start
    } else {
        month_from_key(&estimate.month)
    };
    let last_day = i64::from(first.days_in_month());
    let day = estimate
        .day
        .unwrap_or(last_day)
        .min(last_day)
        .max(i64::from(first.day()));

    first
        .with()
        .day(i8::try_from(day).expect("a day of the month"))
        .build()
        .expect("a day of the month")
}

/// Adds what each transfer out of an account moves of a day's income, in their order: its share,
/// and never more than the others left; when `is_start`, also what it still had to move. A transfer
/// moves nothing outside its months, so the income then stays. Returns how much of the day's
/// estimated income moved on.
fn move_on(
    transfers: &[&FollowingTransfer],
    date: Date,
    landed: Landed,
    is_start: bool,
    occurrences: &mut Vec<Occurrence>,
) -> i64 {
    let income = landed.lines + landed.estimates;
    let month = month_key(date);
    let mut left = income;
    let mut estimated = 0;

    for transfer in transfers.iter().filter(|transfer| transfer.moves_in(&month)) {
        let part = share_of(income, transfer.share_ppm).min(left);
        let amount = part + if is_start { transfer.pending.max(0) } else { 0 };
        left -= part;
        estimated += share_of(landed.estimates, transfer.share_ppm).min(part);

        if amount > 0 {
            occurrences.push(Occurrence {
                item_id: transfer.item_id.clone(),
                account_id: transfer.account_id.clone(),
                destination_account_id: Some(transfer.destination_account_id.clone()),
                date,
                occurrence_date: date,
                amount: -amount,
                follows_income: true,
            });
        }
    }

    estimated
}
