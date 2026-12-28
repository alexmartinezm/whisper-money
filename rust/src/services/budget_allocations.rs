//! What a budget's periods may spend: the regular amount, which every open period follows, and the
//! one-off amount a single period holds instead, remembering the regular one it goes back to.

use laravel::db;
use laravel::model::update;
use laravel::prelude::*;
use laravel::str::Uuid;
use laravel::time::ToSpan;
use laravel::time::civil::Date;
use laravel::validation::invalid;

use crate::models::concerns::{Archivable, SoftDeletes};
use crate::models::{Budget, BudgetPeriod};
use crate::services::{budget_notifications, budget_periods};

/// How far ahead of the owner's today a one-off amount may land.
const ONE_OFF_HORIZON_MONTHS: i64 = 12;

/// The period a one-off amount went to and the one after it, which keeps the regular one.
#[derive(Clone, Debug)]
pub struct PeriodAllocation {
    pub period: BudgetPeriod,
    pub following: BudgetPeriod,
}

/// Moves the regular amount of the period in progress and every later one. A period holding a
/// one-off amount keeps it: only what it goes back to moves. Call it in a transaction.
///
/// # Errors
///
/// Fails when the periods can't be read or written.
pub async fn change_regular(budget: &mut Budget, amount: i64) -> laravel::Result<()> {
    budget.load_missing(Budget::user).await?;
    let open = BudgetPeriod::budget_id.eq(budget.id) & BudgetPeriod::end_date.ge(budget.owner_today());
    let regular = BudgetPeriod::regular_allocated_amount.is_null();
    let one_off = BudgetPeriod::regular_allocated_amount.is_not_null();

    BudgetPeriod::query()
        .filter(open.clone() & regular)
        .update()
        .allocated_amount(amount)
        .await?;
    BudgetPeriod::query()
        .filter(open.clone() & one_off.clone() & BudgetPeriod::allocated_amount.ne(amount))
        .update()
        .regular_allocated_amount(Some(amount))
        .await?;
    BudgetPeriod::query()
        .filter(open & one_off & BudgetPeriod::allocated_amount.eq(amount))
        .update()
        .regular_allocated_amount(None::<i64>)
        .await?;

    Ok(())
}

/// Gives the period covering `day`, the one in progress or a later one, its own amount, or with
/// `None` puts it back on the regular one. Every other period keeps its amount. The periods up to
/// that day are opened one by one, so none is missing between them.
///
/// # Errors
///
/// Fails with a validation error on `date` when that period has closed or is too far ahead, on
/// `budget` when the budget is archived, and when the periods can't be read or written.
pub async fn allocate_period(budget: &mut Budget, day: Date, amount: Option<i64>) -> laravel::Result<PeriodAllocation> {
    db::transaction(async |_| {
        lock_running(budget).await?;
        let today = owner_today(budget).await?;
        let current = match budget.current_period().await? {
            Some(current) => current,
            None => budget_periods::generate_period(budget, None, Some(today), false).await?,
        };
        if day < current.start_date {
            invalid!(date => "That period has already closed; only the period in progress and future ones can change.");
        }
        if day > today.saturating_add(ONE_OFF_HORIZON_MONTHS.months()) {
            invalid!(date => format!(
                "A one-off allocation can be set at most {ONE_OFF_HORIZON_MONTHS} months ahead."
            ));
        }

        let mut period = current.clone();
        while period.end_date < day {
            let successor = budget_periods::ensure_successor(budget, &period).await?;
            // Not every stored chain tiles cleanly: one that doesn't advance would loop forever.
            if successor.end_date <= period.end_date {
                invalid!(date => "The budget periods leading to that date could not be resolved.");
            }
            period = successor;
        }

        let allocation = write_one_off(budget, period, amount).await?;
        if allocation.period.id == current.id {
            budget_notifications::settle_limit_alerts(&allocation.period).await?;
        }

        Ok(allocation)
    })
    .await
}

/// Plans the period right after the one in progress, the only one `period_id` may name.
///
/// # Errors
///
/// Aborts with a `404` for any other period, and fails as [`allocate_period`].
pub async fn plan_next_period(budget: &mut Budget, period_id: Uuid, amount: i64) -> laravel::Result<BudgetPeriod> {
    db::transaction(async |_| {
        lock_running(budget).await?;
        let current = budget.current_period().await?.or_abort(404)?;
        let next = budget_periods::ensure_successor(budget, &current).await?;
        if next.id != period_id {
            laravel::abort!(404);
        }

        Ok(write_one_off(budget, next, Some(amount)).await?.period)
    })
    .await
}

/// Writes one period's own amount, or puts it back on the regular one. An amount equal to the
/// regular one is no exception, so it leaves no mark.
async fn write_one_off(
    budget: &mut Budget,
    mut period: BudgetPeriod,
    amount: Option<i64>,
) -> laravel::Result<PeriodAllocation> {
    let regular = period.regular_allocation();
    let following = budget_periods::ensure_successor(budget, &period).await?;
    let allocated_amount = amount.unwrap_or(regular);
    update!(period {
        allocated_amount,
        regular_allocated_amount: (allocated_amount != regular).then_some(regular),
    })
    .await?;

    Ok(PeriodAllocation { period, following })
}

async fn owner_today(budget: &mut Budget) -> laravel::Result<Date> {
    budget.load_missing(Budget::user).await?;

    Ok(budget.owner_today())
}

/// Takes the budget's row, so two edits of its amounts or its tracking queue up, and refuses one
/// archived meanwhile.
///
/// # Errors
///
/// Fails with a validation error on `budget` when it is archived, and when it can't be read.
pub(super) async fn lock_running(budget: &Budget) -> laravel::Result<()> {
    let locked = Budget::query()
        .filter(Budget::id.eq(budget.id) & Budget::not_deleted())
        .lock_for_update()
        .first()
        .await?
        .or_abort(404)?;
    if locked.is_archived() {
        invalid!(budget => "An archived budget cannot be changed.");
    }

    Ok(())
}
