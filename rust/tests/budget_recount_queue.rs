use std::sync::Arc;
use std::sync::atomic::{AtomicBool, Ordering};

use app::models::{Budget, BudgetPeriod, Category, User};
use app::services::budgets::{self, BudgetChanges};
use laravel::db;
use laravel::model::create;
use laravel::testing::prelude::*;
use laravel::time::Timestamp;
use laravel::time::civil::date;

use crate::support::fail_queries;

fn queued_in_the_database() -> Application {
    app::testing::configure()
        .with_env("QUEUE_CONNECTION", "database")
        .create()
}

#[laravel::test(app = queued_in_the_database)]
async fn an_edit_whose_recount_cannot_be_queued_can_be_sent_again(app: Application) -> laravel::Result<()> {
    app.travel_to("2026-08-15T12:00:00Z".parse::<Timestamp>()?);
    let user = User::factory().create().await?;
    let mut budget = create!(Budget::factory().monthly() { user_id: user.id, period_start_day: Some(1) }).await?;
    let food = create!(Category::factory() { user_id: user.id }).await?;
    let travel = create!(Category::factory() { user_id: user.id }).await?;
    budget.categories().attach(food.id).await?;
    let period = create!(BudgetPeriod::factory() {
        budget_id: budget.id,
        start_date: date(2026, 8, 1),
        end_date: date(2026, 8, 31),
    })
    .await?;
    let edit = BudgetChanges {
        category_ids: Some(vec![travel.id]),
        ..BudgetChanges::default()
    };
    let is_processing = async || {
        BudgetPeriod::find_or_fail(period.id)
            .await
            .map(|period| period.processing_historical)
    };
    let queue_is_down = Arc::new(AtomicBool::new(true));
    let down = Arc::clone(&queue_is_down);
    fail_queries(move |sql| down.load(Ordering::Relaxed) && sql.contains("into `jobs`"));

    assert!(budgets::update(&mut budget, edit.clone(), None).await.is_err());
    assert!(!is_processing().await?);
    assert_eq!(db::table("jobs").count().await?, 0);

    queue_is_down.store(false, Ordering::Relaxed);
    budgets::update(&mut budget, edit, None).await?;
    assert!(is_processing().await?);
    assert!(db::table("jobs").count().await? > 0);
    assert_eq!(budget.categories().pluck(Category::id).await?, [travel.id]);

    Ok(())
}
