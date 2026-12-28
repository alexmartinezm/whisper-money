//! Pointing an existing budget at other categories or labels.

use std::collections::HashSet;

use laravel::model::update;
use laravel::str::Uuid;
use laravel::time::civil::Date;
use laravel::validation::invalid;

use crate::jobs::{AssignHistoricalTransactionsToBudget, RebuildCatchAllBudgetPeriods};
use crate::models::{Budget, BudgetPeriod, Category, Label};

/// Replaces what the budget tracks; a list left `None` stays as it is. Returns whether anything
/// changed, in which case the caller queues [`recalculate`] once its transaction commits. An
/// archived label the budget already tracks may stay, but none can be added.
///
/// # Errors
///
/// Fails with a validation error on `tracking` for a catch-all, on `selection` when nothing would
/// be tracked, on `label_ids` for a label archived, and when the rows can't be read or written.
pub(super) async fn replace(
    budget: &mut Budget,
    category_ids: Option<&[Uuid]>,
    label_ids: Option<&[Uuid]>,
) -> laravel::Result<bool> {
    if category_ids.is_none() && label_ids.is_none() {
        return Ok(false);
    }
    if budget.is_catch_all {
        invalid!(tracking => "A catch-all budget cannot have categories or labels.");
    }

    let tracked_categories = budget.categories().pluck(Category::id).await?;
    let tracked_labels = budget.labels().pluck(Label::id).await?;
    let category_ids = category_ids.unwrap_or(&tracked_categories);
    let label_ids = label_ids.unwrap_or(&tracked_labels);
    if let Some(label) = Label::first_newly_archived(label_ids, &tracked_labels).await? {
        invalid!(label_ids => label.archived_message());
    }
    if category_ids.is_empty() && label_ids.is_empty() {
        invalid!(selection => "You must select at least one category or label.");
    }
    if same(category_ids, &tracked_categories) && same(label_ids, &tracked_labels) {
        return Ok(false);
    }

    budget.categories().sync(category_ids).await?;
    budget.labels().sync(label_ids).await?;
    budget.load_missing(Budget::user).await?;
    update!(BudgetPeriod::query().filter(open_periods(budget)) {
        processing_historical: true,
    })
    .await?;

    Ok(true)
}

/// Queues the recount of the period in progress and those already opened after it, and of what the
/// catch-all absorbs over them. Closed periods keep what they counted.
///
/// # Errors
///
/// Fails when the periods can't be read or the jobs can't be queued.
pub(super) async fn recalculate(budget: &mut Budget) -> laravel::Result<()> {
    budget.load_missing(Budget::user).await?;
    let today = budget.owner_today();
    let periods = BudgetPeriod::query()
        .filter(open_periods(budget))
        .order_by(BudgetPeriod::start_date)
        .get()
        .await?;
    let until: Date = periods.iter().map(|period| period.end_date).max().unwrap_or(today);

    for period in periods {
        AssignHistoricalTransactionsToBudget {
            budget: budget.clone(),
            period,
        }
        .dispatch()
        .await?;
    }
    RebuildCatchAllBudgetPeriods {
        user_id: budget.user_id.to_string(),
        from: today.to_string(),
        to: until.to_string(),
    }
    .dispatch()
    .await?;

    Ok(())
}

fn open_periods(budget: &Budget) -> laravel::db::Condition {
    BudgetPeriod::budget_id.eq(budget.id) & BudgetPeriod::end_date.ge(budget.owner_today())
}

fn same(left: &[Uuid], right: &[Uuid]) -> bool {
    left.iter().collect::<HashSet<_>>() == right.iter().collect::<HashSet<_>>()
}
