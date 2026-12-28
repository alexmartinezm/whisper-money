//! Where budgets stand against their limits: one period's status, and the totals of the budgets
//! page over every budget's period in progress. What was carried over counts in neither, as on the
//! cards and in the limit emails.

use std::collections::HashMap;

use laravel::str::Uuid;
use serde::Serialize;

use crate::enums::BudgetPeriodType;
use crate::models::Budget;
use crate::models::concerns::Archivable;

/// The share of the limit, as a percentage, that counts as close to it: the limit email's.
const CLOSE_TO_LIMIT_PERCENTAGE: i128 = 90;

#[derive(Clone, Copy, Debug, PartialEq, Eq, Serialize)]
#[serde(rename_all = "snake_case")]
pub enum LimitStatus {
    OnTrack,
    CloseToLimit,
    OverLimit,
}

impl LimitStatus {
    /// Compared as whole amounts, so 89.99 % never rounds up to close. Without a limit there is
    /// none to reach.
    #[must_use]
    pub fn of(spent: i64, allocated: i64) -> Self {
        let (spent, allocated) = (i128::from(spent), i128::from(allocated));
        if allocated <= 0 {
            Self::OnTrack
        } else if spent >= allocated {
            Self::OverLimit
        } else if spent * 100 >= allocated * CLOSE_TO_LIMIT_PERCENTAGE {
            Self::CloseToLimit
        } else {
            Self::OnTrack
        }
    }
}

/// A budget's period in progress, as the totals read it.
#[derive(Clone, Copy, Debug)]
pub struct Standing {
    pub allocated: i64,
    pub spent: i64,
}

#[derive(Clone, Debug, Serialize)]
pub struct Totals {
    pub budgets_count: usize,
    pub total_allocated: i64,
    pub total_available: i64,
    pub total_spent: i64,
    pub total_remaining: i64,
    pub percentage_used: f64,
    pub status: LimitStatus,
    pub over_limit_count: usize,
    pub close_to_limit_count: usize,
}

impl Totals {
    fn of(standings: &[Standing]) -> Self {
        let allocated: i64 = standings.iter().map(|standing| standing.allocated).sum();
        let spent: i64 = standings.iter().map(|standing| standing.spent).sum();
        let count = |status: LimitStatus| {
            standings
                .iter()
                .filter(|standing| LimitStatus::of(standing.spent, standing.allocated) == status)
                .count()
        };

        Self {
            budgets_count: standings.len(),
            total_allocated: allocated,
            total_available: allocated,
            total_spent: spent,
            total_remaining: allocated - spent,
            percentage_used: percentage(spent, allocated),
            status: LimitStatus::of(spent, allocated),
            over_limit_count: count(LimitStatus::OverLimit),
            close_to_limit_count: count(LimitStatus::CloseToLimit),
        }
    }
}

#[derive(Clone, Debug, Serialize)]
pub struct Group {
    pub period_type: BudgetPeriodType,
    #[serde(flatten)]
    pub totals: Totals,
}

/// Every budget's totals but the catch-all's, which stand apart: it takes what the others leave, so
/// adding its limit to theirs would count that money twice.
#[derive(Clone, Debug, Serialize)]
pub struct Summary {
    #[serde(flatten)]
    pub totals: Totals,
    /// The same by cadence, in the order of [`BudgetPeriodType::ALL`].
    pub groups: Vec<Group>,
    pub catch_all: Option<Totals>,
}

/// The totals over the running budgets with a period in progress, given by budget id.
#[must_use]
pub fn of(budgets: &[Budget], standings: &HashMap<Uuid, Standing>) -> Summary {
    let standing_of = |wanted: &dyn Fn(&Budget) -> bool| -> Vec<Standing> {
        budgets
            .iter()
            .filter(|budget| !budget.is_archived() && wanted(budget))
            .filter_map(|budget| standings.get(&budget.id).copied())
            .collect()
    };
    let catch_all = standing_of(&|budget| budget.is_catch_all);

    Summary {
        totals: Totals::of(&standing_of(&|budget| !budget.is_catch_all)),
        groups: BudgetPeriodType::ALL
            .into_iter()
            .filter_map(|period_type| {
                let group = standing_of(&|budget| !budget.is_catch_all && budget.period_type == period_type);

                (!group.is_empty()).then(|| Group {
                    period_type,
                    totals: Totals::of(&group),
                })
            })
            .collect(),
        catch_all: (!catch_all.is_empty()).then(|| Totals::of(&catch_all)),
    }
}

/// How much of the limit is spent, to one decimal; 0 without a limit.
#[allow(clippy::cast_precision_loss, reason = "minor-unit amounts, far below 2^52")]
fn percentage(spent: i64, allocated: i64) -> f64 {
    if allocated <= 0 {
        return 0.0;
    }

    (spent as f64 / allocated as f64 * 1000.0).round() / 10.0
}
