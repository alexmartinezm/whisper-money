use laravel::model::update;
use laravel::queue::{IntoMiddleware, Queueable, job};
use laravel::str::Uuid;
use serde::Serialize;

use super::RebuildCatchAllBudgetPeriods;
use crate::models::concerns::SoftDeletes;
use crate::models::{Budget, BudgetPeriod};
use crate::parity::PortOf;
use crate::queue::middleware::WithoutOverlapping;
use crate::services::budget_tracking;

#[derive(Queueable, Serialize)]
pub struct RecountBudget {
    pub budget_id: Uuid,
}

// A run that waits for another spends a try each time, so it is retried for a while instead.
#[job(queue = "budgets", retry_for = 15.minutes(), max_errors = 3, backoff = 10.seconds())]
impl RecountBudget {
    fn middleware(&self) -> impl IntoMiddleware {
        WithoutOverlapping::new::<Self>(self.budget_id)
            .release_after(std::time::Duration::from_secs(10))
            .expire_after(std::time::Duration::from_secs(600))
    }

    async fn handle(self) -> laravel::Result<()> {
        let Some(budget) = Budget::query()
            .filter(Budget::id.eq(self.budget_id) & Budget::not_deleted())
            .with(Budget::user)
            .first()
            .await?
        else {
            return Ok(());
        };
        let today = budget.owner_today();
        // A period can end between the edit that flagged it and this run.
        let periods = budget
            .periods()
            .filter(BudgetPeriod::end_date.ge(today) | BudgetPeriod::processing_historical.eq(true))
            .order_by(BudgetPeriod::start_date)
            .get()
            .await?;
        for period in &periods {
            budget_tracking::recount(period).await?;
        }

        let last_days = periods.iter().map(|period| period.end_date);
        let to = last_days.clone().max().unwrap_or(today);
        RebuildCatchAllBudgetPeriods {
            user_id: budget.user_id.to_string(),
            from: last_days.min().unwrap_or(today).min(today).to_string(),
            to: to.to_string(),
        }
        .dispatch()
        .await?;

        Ok(())
    }

    async fn failed(self, _error: &laravel::Error) -> laravel::Result<()> {
        update!(BudgetPeriod::query().filter(BudgetPeriod::budget_id.eq(self.budget_id)) {
            processing_historical: false,
        })
        .await?;

        Ok(())
    }
}

impl PortOf for RecountBudget {
    const STORED_CLASS: &'static str = "App\\Jobs\\RecountBudget";
}
