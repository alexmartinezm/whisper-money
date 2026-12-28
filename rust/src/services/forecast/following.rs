//! An income estimate without a day is spread over the month, so it counts on the last day.
//! Replacing the input's occurrences keeps a second run a no-op.

use std::borrow::Cow;
use std::collections::{BTreeMap, HashMap, HashSet};

use laravel::time::civil::Date;
use serde::{Deserialize, Serialize};

use crate::services::forecast::calendar::{month_from_key, month_key};
use crate::services::forecast::occurrences::Occurrence;
use crate::services::forecast::projector::{MonthlyEstimate, ProjectionInput};

const MILLION: i64 = 1_000_000;

/// `from_month` and `until_month` are `Y-m`, both inclusive.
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

/// Split so that no product passes 2^53, which keeps the client engine exact.
#[must_use]
pub const fn share_of(amount: i64, share_ppm: i64) -> i64 {
    amount / MILLION * share_ppm + (amount % MILLION) * share_ppm / MILLION
}

pub struct Derived<'a> {
    pub occurrences: Cow<'a, [Occurrence]>,
    pub estimated: HashMap<String, HashMap<String, i64>>,
}

#[derive(Clone, Copy, Default)]
struct Landed {
    lines: i64,
    estimates: i64,
}

type LandedByDay = BTreeMap<Date, Landed>;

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
