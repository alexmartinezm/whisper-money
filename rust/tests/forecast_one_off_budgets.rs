//! The forecast stands on a budget's regular amount, and on a one-off amount only in the month
//! that period is about.

use std::collections::HashMap;

use app::enums::{AccountType, CategoryType};
use app::models::{Account, Budget, BudgetPeriod, Category, Transaction, User};
use app::services::forecast::budget_targets::{self, BudgetLimit};
use app::services::forecast::plan;
use laravel::model::create;
use laravel::str::Uuid;
use laravel::testing::prelude::*;
use laravel::time::civil::Date;

struct World {
    user: User,
    food: Category,
    groceries: Category,
    budget: Budget,
}

fn day(text: &str) -> Date {
    text.parse().expect("a Y-m-d date")
}

async fn category(user: &User, parent_id: Option<Uuid>) -> laravel::Result<Category> {
    create!(Category::factory() { user_id: user.id, r#type: CategoryType::Expense, parent_id: parent_id }).await
}

async fn budget_over(user: &User, category: &Category) -> laravel::Result<Budget> {
    let budget = create!(Budget::factory().monthly() { user_id: user.id, period_start_day: Some(1) }).await?;
    budget.categories().attach(category.id).await?;

    Ok(budget)
}

async fn period(
    budget: &Budget,
    from: &str,
    to: &str,
    allocated_amount: i64,
    regular: Option<i64>,
) -> laravel::Result<()> {
    create!(BudgetPeriod::factory() {
        budget_id: budget.id,
        start_date: day(from),
        end_date: day(to),
        allocated_amount,
        regular_allocated_amount: regular,
    })
    .await?;

    Ok(())
}

async fn world() -> laravel::Result<World> {
    let user = create!(User::factory() { currency_code: "EUR" }).await?;
    // The personal space is provisioned after the insert: read the row back.
    let user = User::find_or_fail(user.id).await?;
    let food = category(&user, None).await?;
    let groceries = category(&user, Some(food.id)).await?;
    let budget = budget_over(&user, &groceries).await?;
    period(&budget, "2026-11-01", "2026-11-30", 60_000, None).await?;

    Ok(World {
        user,
        food,
        groceries,
        budget,
    })
}

impl World {
    async fn limit(&self, others: &[&Category]) -> laravel::Result<BudgetLimit> {
        let mut parents = HashMap::from([(self.groceries.id, self.food.id), (self.food.id, self.food.id)]);
        parents.extend(others.iter().map(|category| (category.id, self.food.id)));
        let space = self.user.current_space_id.expect("a current space");
        let targets = budget_targets::by_parent(self.user.id, space, &parents).await?;
        assert_eq!(targets.len(), 1);
        assert_eq!(targets[0].0, self.food.id);

        Ok(targets[0].1.clone())
    }
}

fn limit(regular: i64, one_off: &[(&str, i64)]) -> BudgetLimit {
    BudgetLimit {
        regular,
        one_off: one_off
            .iter()
            .map(|(month, amount)| ((*month).to_owned(), *amount))
            .collect(),
    }
}

#[laravel::test]
async fn a_one_off_amount_counts_for_its_month_and_the_latest_regular_one_for_the_rest(
    _app: Application,
) -> laravel::Result<()> {
    let world = world().await?;
    assert_eq!(world.limit(&[]).await?, limit(60_000, &[]));

    period(&world.budget, "2026-12-01", "2026-12-31", 150_000, Some(60_000)).await?;
    assert_eq!(world.limit(&[]).await?, limit(60_000, &[("2026-12", 150_000)]));

    period(&world.budget, "2027-01-01", "2027-01-31", 70_000, None).await?;
    assert_eq!(world.limit(&[]).await?, limit(70_000, &[("2026-12", 150_000)]));

    Ok(())
}

#[laravel::test]
async fn a_one_off_month_adds_to_the_regular_amount_of_the_other_budgets(_app: Application) -> laravel::Result<()> {
    let world = world().await?;
    let dining = category(&world.user, Some(world.food.id)).await?;
    let other = budget_over(&world.user, &dining).await?;
    period(&other, "2026-12-01", "2026-12-31", 20_000, None).await?;
    period(&world.budget, "2026-12-01", "2026-12-31", 10_000, Some(60_000)).await?;

    assert_eq!(world.limit(&[&dining]).await?, limit(80_000, &[("2026-12", 30_000)]));

    Ok(())
}

/// A budget from the 16th: both periods have their middle day in March, and the later one counts.
#[laravel::test]
async fn a_month_stands_on_the_later_of_the_periods_about_it(_app: Application) -> laravel::Result<()> {
    for (later, regular, expected) in [
        (40_000, Some(60_000), limit(60_000, &[("2027-03", 40_000)])),
        (60_000, None, limit(60_000, &[])),
    ] {
        let world = world().await?;
        period(&world.budget, "2027-02-16", "2027-03-15", 45_000, Some(60_000)).await?;
        period(&world.budget, "2027-03-16", "2027-04-15", later, regular).await?;

        assert_eq!(world.limit(&[]).await?, expected);
    }

    let world = world().await?;
    period(&world.budget, "2026-11-25", "2026-12-24", 45_000, Some(60_000)).await?;
    assert_eq!(world.limit(&[]).await?, limit(60_000, &[("2026-12", 45_000)]));

    Ok(())
}

#[laravel::test]
async fn the_plan_takes_900_for_a_one_off_january_and_500_for_february(_app: Application) -> laravel::Result<()> {
    let world = world().await?;
    let checking = create!(Account::factory() {
        user_id: world.user.id,
        r#type: AccountType::Checking,
        currency_code: "EUR",
    })
    .await?;
    for (date, amount) in [
        ("2026-09-10", -55_000),
        ("2026-10-10", -55_000),
        ("2026-11-10", -55_000),
        ("2026-12-03", -5_000),
    ] {
        create!(Transaction::factory() {
            user_id: world.user.id,
            account_id: checking.id,
            category_id: Some(world.groceries.id),
            transaction_date: day(date),
            amount,
            currency_code: "EUR",
        })
        .await?;
    }
    period(&world.budget, "2026-12-01", "2026-12-31", 50_000, None).await?;
    period(&world.budget, "2027-01-01", "2027-01-31", 90_000, Some(50_000)).await?;
    period(&world.budget, "2027-02-01", "2027-02-28", 50_000, None).await?;

    let space = world.user.current_space_id.expect("a current space");
    let plan = plan::build(&world.user, space, None, 3, day("2026-12-09")).await?;
    let mut estimates: Vec<_> = plan
        .category_estimates
        .iter()
        .filter(|estimate| estimate.category_id == Some(world.food.id))
        .map(|estimate| (estimate.month.as_str(), estimate.amount, estimate.budget_amount))
        .collect();
    estimates.sort_unstable();

    assert_eq!(
        estimates,
        [
            ("2026-12", 45_000, Some(50_000)),
            ("2027-01", 90_000, Some(90_000)),
            ("2027-02", 50_000, Some(50_000)),
        ]
    );

    Ok(())
}
