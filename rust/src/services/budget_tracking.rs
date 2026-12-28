use laravel::db;
use laravel::model::update;
use laravel::str::Uuid;
use laravel::validation::invalid;

use crate::jobs::budgets::RecountBudget;
use crate::models::{Budget, BudgetPeriod, Category, Label};
use crate::services::budget_transactions::BudgetTransactions;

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
}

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

    budget.load_missing(Budget::user).await?;
    let today = budget.owner_today();
    let before = Tracking::of(budget.id).await?;
    if sorted(category_ids) == before.category_ids && sorted(label_ids) == before.label_ids {
        return Ok(false);
    }

    let waiting = BudgetPeriod::budget_id.eq(budget.id)
        & BudgetPeriod::end_date.lt(today)
        & BudgetPeriod::processing_historical.eq(true);
    // Last chance to count a closed period by what the budget tracked: its own backfill comes too late.
    for period in BudgetPeriod::query().filter(waiting.clone()).get().await? {
        BudgetTransactions::default()
            .assign_historical_transactions_to_period(&period)
            .await?;
    }
    update!(BudgetPeriod::query().filter(waiting) { processing_historical: false }).await?;

    budget.categories().sync(category_ids).await?;
    budget.labels().sync(label_ids).await?;
    let open = BudgetPeriod::budget_id.eq(budget.id) & BudgetPeriod::end_date.ge(today);
    update!(BudgetPeriod::query().filter(open) { processing_historical: true }).await?;

    Ok(true)
}

fn sorted(ids: &[Uuid]) -> Vec<Uuid> {
    let mut ids = ids.to_vec();
    ids.sort_unstable();
    ids.dedup();

    ids
}

pub async fn recount(period: &BudgetPeriod) -> laravel::Result<usize> {
    let counted = Tracking::of(period.budget_id).await?;
    let created = BudgetTransactions::default().recount_period(period).await?;
    // Under the lock an edit takes, or the flag of one made while this counted would come down over
    // figures of the older tracking.
    let settled = db::transaction(async |_| {
        Budget::query()
            .filter(Budget::id.eq(period.budget_id))
            .lock_for_update()
            .first()
            .await?;
        if Tracking::of(period.budget_id).await? != counted {
            return Ok(false);
        }
        update!(BudgetPeriod::query().filter(BudgetPeriod::id.eq(period.id)) {
            processing_historical: false,
        })
        .await?;

        Ok(true)
    })
    .await?;
    if !settled {
        RecountBudget::ask(period.budget_id).await?;
    }

    Ok(created)
}
