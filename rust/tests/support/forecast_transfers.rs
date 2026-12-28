//! A user whose accounts move money between them, for the tests of the usual transfers.

use app::enums::{AccountType, CategoryType};
use app::features;
use app::models::{Account, AccountBalance, Category, Transaction, User};
use app::services::forecast::plan::{self, ForecastPlan};
use app::services::forecast::projector::{ProjectedMonth, project};
use laravel::model::create;
use laravel::str::Uuid;
use laravel::testing::prelude::*;
use laravel::time::civil::Date;

pub fn day(text: &str) -> Date {
    text.parse().expect("a Y-m-d date")
}

pub async fn forecast_user() -> laravel::Result<User> {
    let user = create!(User::factory().onboarded() { currency_code: "EUR" }).await?;
    user.features().activate(features::forecast).await?;

    // The personal space is provisioned after the insert: read the row back.
    Ok(User::find(user.id).await?.expect("the user"))
}

pub fn space_of(user: &User) -> Uuid {
    user.current_space_id.expect("a current space")
}

/// An account in euros, holding `balance` on `on`.
pub async fn account(user: &User, name: &str, kind: AccountType, on: &str, balance: i64) -> laravel::Result<Account> {
    let account = create!(Account::factory() {
        user_id: user.id,
        name: name,
        r#type: kind,
        currency_code: "EUR",
    })
    .await?;
    hold(&account, on, balance).await?;

    Ok(account)
}

pub async fn hold(account: &Account, on: &str, balance: i64) -> laravel::Result<()> {
    create!(AccountBalance::factory() {
        account_id: account.id,
        balance_date: day(on),
        balance,
    })
    .await?;

    Ok(())
}

pub async fn category(user: &User, kind: CategoryType, name: &str) -> laravel::Result<Category> {
    create!(Category::factory() { user_id: user.id, r#type: kind, name: name }).await
}

pub async fn charge(
    account: &Account,
    on: &str,
    amount: i64,
    category: Option<&Category>,
) -> laravel::Result<Transaction> {
    create!(Transaction::factory() {
        user_id: account.user_id,
        account_id: account.id,
        category_id: category.map(|category| category.id),
        description: category.map_or("TRANSFER", |category| category.name.as_str()),
        transaction_date: day(on),
        amount,
        currency_code: "EUR",
    })
    .await
}

/// What leaves `from` and lands in `to`, as two bank rows.
pub async fn move_between(from: &Account, to: &Account, on: &str, amount: i64) -> laravel::Result<()> {
    charge(from, on, -amount, None).await?;
    charge(to, on, amount, None).await?;

    Ok(())
}

/// The plan of every account from the user's today.
pub async fn plan_over(user: &User, horizon_months: i32) -> laravel::Result<ForecastPlan> {
    plan::build(user, space_of(user), None, horizon_months, user.local_today()).await
}

/// What the plan moves from one account to the other, by date.
pub fn moves(plan: &ForecastPlan, from: &Account, to: &Account) -> Vec<(String, i64)> {
    let mut moves: Vec<(String, i64)> = plan
        .input
        .occurrences
        .iter()
        .filter(|occurrence| {
            occurrence.account_id == from.id.to_string() && occurrence.destination_account_id == Some(to.id.to_string())
        })
        .map(|occurrence| (occurrence.date.to_string(), -occurrence.amount))
        .collect();
    moves.sort();

    moves
}

/// The moves of one `Y-m` month.
pub fn moves_in(plan: &ForecastPlan, from: &Account, to: &Account, month: &str) -> Vec<(String, i64)> {
    let mut moves = moves(plan, from, to);
    moves.retain(|(date, _)| date.starts_with(month));

    moves
}

pub fn dated(moves: &[(&str, i64)]) -> Vec<(String, i64)> {
    moves
        .iter()
        .map(|(date, amount)| ((*date).to_owned(), *amount))
        .collect()
}

/// The account's projected months.
pub fn months_of(plan: &ForecastPlan, account: &Account) -> Vec<ProjectedMonth> {
    let id = account.id.to_string();

    project(&plan.input)
        .accounts
        .into_iter()
        .find(|projection| projection.account_id == id)
        .expect("the account")
        .months
}

pub fn month_of(plan: &ForecastPlan, account: &Account, month: &str) -> ProjectedMonth {
    months_of(plan, account)
        .into_iter()
        .find(|projected| projected.month == month)
        .expect("the month")
}
