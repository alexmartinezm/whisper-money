//! The limits the estimates stand on, read from the budgets.

use std::collections::{HashMap, HashSet};

use laravel::prelude::*;
use laravel::str::Uuid;
use laravel::time::ToSpan;

use super::estimates::sole_parent;
use crate::enums::BudgetPeriodType;
use crate::models::concerns::{Archivable, BelongsToSpace, SoftDeletes};
use crate::models::{Budget, BudgetPeriod};

/// A parent category's monthly limit, and that of the months a period holds a one-off amount in.
#[derive(Clone, Debug, Default, PartialEq, Eq)]
pub struct BudgetLimit {
    pub regular: i64,
    /// By `Y-m` month.
    pub one_off: HashMap<String, i64>,
}

impl BudgetLimit {
    #[must_use]
    pub fn of_month(&self, month: &str) -> i64 {
        self.one_off.get(month).copied().unwrap_or(self.regular)
    }
}

/// The limit of each parent category a budget fits: a live monthly budget that is not a catch-all,
/// tracks no label and only categories under one parent. Several fitting the same parent add up;
/// amounts are the latest period's regular limit, but in the months of a one-off amount.
///
/// # Errors
///
/// Fails when the budgets can't be read.
pub async fn by_parent(
    user_id: Uuid,
    space_id: Uuid,
    parents: &HashMap<Uuid, Uuid>,
) -> laravel::Result<Vec<(Uuid, BudgetLimit)>> {
    let budgets = Budget::query()
        .filter(
            Budget::user_id.eq(user_id)
                & Budget::for_space(space_id)
                & Budget::not_deleted()
                & Budget::not_archived()
                & Budget::is_catch_all.eq(false)
                & Budget::period_type.eq(BudgetPeriodType::Monthly),
        )
        .doesnt_have(Budget::labels)
        .with(Budget::categories)
        .with(Budget::periods.query(|periods| periods.order_by(BudgetPeriod::start_date.desc())))
        .get()
        .await?;
    let mut targets: Vec<(Uuid, Vec<BudgetLimit>)> = Vec::new();

    for budget in &budgets {
        let periods: Vec<&BudgetPeriod> = budget.periods.iter().collect();
        if let (Some(parent), Some(latest)) = (sole_parent(budget, parents), periods.first()) {
            let limit = BudgetLimit {
                regular: latest.regular_allocation(),
                one_off: one_off_months(&periods),
            };
            match targets.iter_mut().find(|(seen, _)| *seen == parent) {
                Some((_, limits)) => limits.push(limit),
                None => targets.push((parent, vec![limit])),
            }
        }
    }

    Ok(targets
        .into_iter()
        .map(|(parent, limits)| (parent, added_up(&limits)))
        .collect())
}

fn added_up(limits: &[BudgetLimit]) -> BudgetLimit {
    let months: HashSet<&String> = limits.iter().flat_map(|limit| limit.one_off.keys()).collect();

    BudgetLimit {
        regular: limits.iter().map(|limit| limit.regular).sum(),
        one_off: months
            .into_iter()
            .map(|month| (month.clone(), limits.iter().map(|limit| limit.of_month(month)).sum()))
            .collect(),
    }
}

/// The one-off amount of each month a budget has one for, given its periods latest first. A month
/// stands on one period only: when two are about it, the later one counts, one-off or not.
fn one_off_months(periods: &[&BudgetPeriod]) -> HashMap<String, i64> {
    let mut taken = HashSet::new();
    let mut amounts = HashMap::new();
    for period in periods {
        let month = month_of(period);
        if taken.insert(month.clone()) && period.is_one_off() {
            amounts.insert(month, period.allocated_amount);
        }
    }

    amounts
}

/// The `Y-m` month a period is about: the one its middle day falls in.
fn month_of(period: &BudgetPeriod) -> String {
    let days = (period.end_date - period.start_date).get_days();

    period
        .start_date
        .saturating_add((days / 2).days())
        .strftime("%Y-%m")
        .to_string()
}
