//! `list_balances`: the balance snapshots the assistant reads.

use app::models::{Account, AccountBalance, BankingConnection, Space, User};
use laravel::model::create;
use laravel::testing::prelude::*;
use laravel::time::civil::{Date, date};
use serde_json::{Value, json};

use crate::mcp::{call_with, text};

async fn result_of(app: &Application, user: &User, arguments: Value) -> laravel::Result<Value> {
    let params = json!({ "name": "list_balances", "arguments": arguments });

    call_with(app, user, &["mcp:read"], params).await
}

async fn listed(app: &Application, user: &User, arguments: Value) -> laravel::Result<Vec<Value>> {
    let result = result_of(app, user, arguments).await?;
    assert_eq!(result["isError"], false, "{result}");
    let answer: Value = serde_json::from_str(text(&result))?;

    Ok(answer["balances"].as_array().expect("balances").clone())
}

fn column(balances: &[Value], name: &str) -> Vec<Value> {
    balances.iter().map(|balance| balance[name].clone()).collect()
}

async fn snapshot(account: &Account, balance_date: Date) -> laravel::Result<AccountBalance> {
    create!(AccountBalance::factory() { account_id: account.id, balance_date }).await
}

#[laravel::test]
async fn it_lists_the_snapshots_of_a_space_newest_first(app: Application) -> laravel::Result<()> {
    let user = User::factory().onboarded().create().await?;
    let account = create!(Account::factory() { user_id: user.id }).await?;
    snapshot(&account, date(2026, 1, 31)).await?;
    let newest = create!(AccountBalance::factory() {
        account_id: account.id,
        balance_date: date(2026, 3, 31),
        balance: 125_000,
        invested_amount: Some(100_000_i64),
    })
    .await?;
    snapshot(&account, date(2026, 2, 28)).await?;

    let balances = listed(&app, &user, json!({})).await?;

    assert_eq!(
        column(&balances, "balance_date"),
        ["2026-03-31", "2026-02-28", "2026-01-31"]
    );
    assert_eq!(
        balances[0],
        json!({
            "id": newest.id,
            "account_id": account.id,
            "balance_date": "2026-03-31",
            "balance": 125_000,
            "invested_amount": 100_000,
        })
    );

    Ok(())
}

#[laravel::test]
async fn it_filters_by_account_dates_and_limit(app: Application) -> laravel::Result<()> {
    let user = User::factory().onboarded().create().await?;
    let current = create!(Account::factory() { user_id: user.id }).await?;
    let savings = create!(Account::factory() { user_id: user.id }).await?;
    snapshot(&current, date(2026, 1, 31)).await?;
    snapshot(&current, date(2026, 3, 31)).await?;
    snapshot(&savings, date(2026, 2, 28)).await?;

    for (arguments, expected) in [
        (json!({ "account_id": savings.id }), vec!["2026-02-28"]),
        (json!({ "from": "2026-02-01", "to": "2026-03-01" }), vec!["2026-02-28"]),
        (json!({ "from": "2026-02-28", "to": "2026-02-28" }), vec!["2026-02-28"]),
        (json!({ "from": "2026-03-01" }), vec!["2026-03-31"]),
        (json!({ "to": "2026-01-31" }), vec!["2026-01-31"]),
        (json!({ "limit": 1 }), vec!["2026-03-31"]),
        (
            json!({ "account_id": "", "limit": 100 }),
            vec!["2026-03-31", "2026-02-28", "2026-01-31"],
        ),
    ] {
        let balances = listed(&app, &user, arguments.clone()).await?;

        assert_eq!(column(&balances, "balance_date"), expected, "{arguments}");
    }
    for arguments in [json!({ "limit": 0 }), json!({ "from": "someday" })] {
        assert_eq!(
            result_of(&app, &user, arguments.clone()).await?["isError"],
            true,
            "{arguments}"
        );
    }

    Ok(())
}

#[laravel::test]
async fn it_answers_a_hundred_snapshots_unless_asked_for_more(app: Application) -> laravel::Result<()> {
    let user = User::factory().onboarded().create().await?;
    let account = create!(Account::factory() { user_id: user.id }).await?;
    let mut day = date(2026, 1, 1);
    for _ in 0..101 {
        snapshot(&account, day).await?;
        day = day.tomorrow()?;
    }

    assert_eq!(listed(&app, &user, json!({})).await?.len(), 100);
    assert_eq!(listed(&app, &user, json!({ "limit": 101 })).await?.len(), 101);

    Ok(())
}

#[laravel::test]
async fn it_reads_the_snapshots_of_a_connected_account(app: Application) -> laravel::Result<()> {
    let user = User::factory().onboarded().create().await?;
    let connection = create!(BankingConnection::factory() { user_id: user.id }).await?;
    let account = create!(Account::factory() { user_id: user.id, banking_connection_id: Some(connection.id) }).await?;
    let balance = snapshot(&account, date(2026, 4, 30)).await?;

    assert_eq!(
        column(&listed(&app, &user, json!({})).await?, "id"),
        [json!(balance.id)]
    );

    Ok(())
}

#[laravel::test]
async fn it_never_shows_another_space_or_another_user(app: Application) -> laravel::Result<()> {
    let user = User::factory().onboarded().create().await?;
    let housemate = User::factory().onboarded().create().await?;
    let shared = create!(Space::factory() { owner_id: user.id }).await?;
    let day = date(2026, 4, 30);
    let personal = create!(Account::factory() { user_id: user.id }).await?;
    let in_shared = create!(Account::factory() { user_id: user.id, space_id: Some(shared.id) }).await?;
    let housemates = create!(Account::factory() { user_id: housemate.id, space_id: Some(shared.id) }).await?;
    let deleted =
        create!(Account::factory() { user_id: user.id, deleted_at: Some(laravel::now().timestamp()) }).await?;
    let mine = snapshot(&personal, day).await?;
    let mine_shared = snapshot(&in_shared, day).await?;
    snapshot(&housemates, day).await?;
    snapshot(&deleted, day).await?;

    assert_eq!(column(&listed(&app, &user, json!({})).await?, "id"), [json!(mine.id)]);
    assert_eq!(
        column(&listed(&app, &user, json!({ "space": shared.id })).await?, "id"),
        [json!(mine_shared.id)]
    );
    for arguments in [
        json!({ "account_id": housemates.id, "space": shared.id }),
        json!({ "account_id": in_shared.id }),
    ] {
        let result = result_of(&app, &user, arguments).await?;

        assert_eq!(result["isError"], true);
        assert!(
            text(&result).contains("Call list_accounts to see valid ids."),
            "{result}"
        );
    }

    Ok(())
}
