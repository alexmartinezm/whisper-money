use laravel::db;
use laravel::model::update;
use laravel::str::Uuid;
use laravel::validation::invalid;

use crate::models::{Budget, BudgetPeriod, Category, Label};
use crate::services::budget_allocations::lock_running;
use crate::services::budget_transactions::BudgetTransactions;

/// Every id linked, those of deleted categories and labels too, in id order.
#[derive(Clone, Debug, PartialEq, Eq)]
struct Tracking {
    category_ids: Vec<Uuid>,
    label_ids: Vec<Uuid>,
}

impl Tracking {
    async fn of(budget_id: Uuid) -> laravel::Result<Self> {
        let linked = async |table: &str, key: &str| {
            db::table(table)
                .filter(db::col("budget_id").eq(budget_id))
                .order_by(key)
                .pluck::<Uuid>(key)
                .await
        };

        Ok(Self {
            category_ids: linked("budget_category", "category_id").await?,
            label_ids: linked("budget_label", "label_id").await?,
        })
    }

    async fn write(&self, budget: &Budget) -> laravel::Result<()> {
        budget.categories().sync(&self.category_ids).await?;
        budget.labels().sync(&self.label_ids).await?;

        Ok(())
    }
}

/// An edit whose recount is still to be queued.
pub(super) struct Retracked {
    before: Tracking,
    after: Tracking,
    was_processing: bool,
}

/// # Errors
///
/// Fails with a validation error on `tracking`, `selection` or `label_ids`, and when the rows can't
/// be read or written.
pub(super) async fn replace(
    budget: &mut Budget,
    category_ids: Option<&[Uuid]>,
    label_ids: Option<&[Uuid]>,
) -> laravel::Result<Option<Retracked>> {
    if category_ids.is_none() && label_ids.is_none() {
        return Ok(None);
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

    let before = Tracking::of(budget.id).await?;
    budget.categories().sync(category_ids).await?;
    budget.labels().sync(label_ids).await?;
    let after = Tracking::of(budget.id).await?;
    budget.load_missing(Budget::user).await?;
    let open = BudgetPeriod::budget_id.eq(budget.id) & BudgetPeriod::end_date.ge(budget.owner_today());
    let was_processing = BudgetPeriod::query()
        .filter(open.clone() & BudgetPeriod::processing_historical.eq(true))
        .exists()
        .await?;
    // Still processing with nothing changed, the recount an earlier edit asked for may never have
    // been queued.
    if before == after && !was_processing {
        return Ok(None);
    }
    update!(BudgetPeriod::query().filter(open) { processing_historical: true }).await?;

    Ok(Some(Retracked {
        before,
        after,
        was_processing,
    }))
}

impl Retracked {
    /// For a recount that couldn't be queued: sending the edit again must be a change again. An
    /// edit made since stays, and so does the flag of a recount asked for before this one.
    ///
    /// # Errors
    ///
    /// Fails when the rows can't be read or written.
    pub(super) async fn undo(&self, budget: &Budget) -> laravel::Result<()> {
        db::transaction(async |_| {
            lock_running(budget).await?;
            if Tracking::of(budget.id).await? != self.after {
                return Ok(());
            }
            self.before.write(budget).await?;

            if !self.was_processing {
                settle(BudgetPeriod::budget_id.eq(budget.id)).await?;
            }

            Ok(())
        })
        .await
    }
}

/// # Errors
///
/// Fails when the rows can't be read or written.
pub async fn recount(period: &BudgetPeriod) -> laravel::Result<usize> {
    loop {
        let counted = Tracking::of(period.budget_id).await?;
        let created = BudgetTransactions::default().recount_period(period).await?;
        // Under the lock an edit takes: one made while this counted is counted too, or its flag
        // would come down over figures of the older tracking.
        let settled = db::transaction(async |_| {
            Budget::query()
                .filter(Budget::id.eq(period.budget_id))
                .lock_for_update()
                .first()
                .await?;
            if Tracking::of(period.budget_id).await? != counted {
                return Ok(false);
            }
            settle(BudgetPeriod::id.eq(period.id)).await?;

            Ok(true)
        })
        .await?;
        if settled {
            return Ok(created);
        }
    }
}

async fn settle(periods: db::Condition) -> laravel::Result<()> {
    update!(BudgetPeriod::query().filter(periods) { processing_historical: false }).await?;

    Ok(())
}
