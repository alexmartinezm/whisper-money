//! Leaving one account out of the net worth: the switch, and every figure that follows it.

use app::enums::AccountType;
use app::models::{Account, AccountBalance, PersonalAccessToken, RealEstateDetail, User, UserSetting};
use app::services::monthly_summary::builder;
use app::services::widgets::gateway::resolve;
use app::services::widgets::variables::DashboardVariables;
use laravel::http::client;
use laravel::model::{create, update};
use laravel::testing::prelude::*;
use laravel::time::Timestamp;
use laravel::time::civil::date;
use serde_json::{Value, json};

use crate::mcp::{call_with, text};

const MARCH: &str = "from=2026-03-01&to=2026-03-31";

async fn owner() -> laravel::Result<User> {
    create!(User::factory().onboarded() { currency_code: "EUR", timezone: "UTC" }).await
}

async fn holding(user: &User, r#type: AccountType, balance: i64) -> laravel::Result<Account> {
    let account = create!(Account::factory() { user_id: user.id, currency_code: "EUR", r#type }).await?;
    create!(AccountBalance::factory() { account_id: account.id, balance_date: date(2026, 3, 10), balance }).await?;

    Ok(account)
}

async fn fresh(account: &Account) -> laravel::Result<Account> {
    Account::query().find_or_fail(account.id).await
}

fn switch(account: &Account) -> String {
    format!("/accounts/{}/net-worth-inclusion", account.id)
}

async fn include(app: &Application, user: &User, account: &Account, include_in_net_worth: bool) {
    app.patch(switch(account))
        .acting_as(user)
        .json(json!({ "include_in_net_worth": include_in_net_worth }))
        .await
        .assert_redirect();
}

async fn api_net_worth(app: &Application, user: &User) -> laravel::Result<Value> {
    let (_, token) = PersonalAccessToken::issue(user, "api", vec!["api:read".to_owned()], None).await?;
    let response = app
        .get(format!("/api/v1/analytics/net-worth?{MARCH}"))
        .header("authorization", format!("Bearer {token}"))
        .await;
    response.assert_ok();

    Ok(serde_json::from_str::<Value>(&response.text())?["data"].clone())
}

async fn mcp_net_worth(app: &Application, user: &User) -> laravel::Result<Value> {
    let params = json!({ "name": "get_net_worth", "arguments": { "from": "2026-03-01", "to": "2026-03-31" } });

    Ok(serde_json::from_str(text(
        &call_with(app, user, &["mcp:read"], params).await?,
    ))?)
}

async fn widget_net_worth(user: &User) -> laravel::Result<Value> {
    let month = DashboardVariables::new(date(2026, 3, 1), date(2026, 3, 31));
    let params = json!({ "from": "2026-03-01", "to": "2026-03-31" });
    let calls = [(
        "result".to_owned(),
        json!({ "endpoint": "GET /analytics/net-worth", "params": params }),
    )];

    Ok(resolve(user, &calls, &month).await?.remove(0).1.body["data"].clone())
}

#[laravel::test]
async fn an_account_left_out_leaves_every_net_worth_figure_and_comes_back(app: Application) -> laravel::Result<()> {
    let _http = client::fake();
    app.travel_to("2026-04-10T12:00:00Z".parse::<Timestamp>()?);
    let user = owner().await?;
    holding(&user, AccountType::Checking, 100_000).await?;
    let second = holding(&user, AccountType::Savings, 25_000).await?;

    for (included, expected) in [(false, 100_000), (true, 125_000)] {
        include(&app, &user, &second, included).await;

        app.get(format!("/api/dashboard/net-worth?{MARCH}"))
            .acting_as(&user)
            .await
            .assert_ok()
            .assert_json_path("current", expected);
        assert_eq!(api_net_worth(&app, &user).await?["net_worth"], expected);
        assert_eq!(mcp_net_worth(&app, &user).await?["current"]["current"], expected);
        assert_eq!(widget_net_worth(&user).await?["net_worth"], expected);
        let summary = builder::build(&user, date(2026, 3, 1), true).await?;
        assert_eq!(summary["net_worth"]["current"], expected);
    }

    Ok(())
}

#[laravel::test]
async fn an_account_counts_only_when_its_type_does_and_its_own_switch_is_on(app: Application) -> laravel::Result<()> {
    let _http = client::fake();
    let user = owner().await?;
    holding(&user, AccountType::Checking, 100_000).await?;
    let loan = holding(&user, AccountType::Loan, 40_000).await?;
    let mut settings = create!(UserSetting::factory() {
        user_id: user.id,
        include_loans_in_net_worth_chart: false,
    })
    .await?;

    for (type_counts, own_switch, expected) in [
        (false, true, 100_000),
        (false, false, 100_000),
        (true, false, 100_000),
        (true, true, 60_000),
    ] {
        update!(settings {
            include_loans_in_net_worth_chart: type_counts
        })
        .await?;
        include(&app, &user, &loan, own_switch).await;

        app.get(format!("/api/dashboard/net-worth?{MARCH}"))
            .acting_as(&user)
            .await
            .assert_ok()
            .assert_json_path("current", expected);
    }

    Ok(())
}

#[laravel::test]
async fn the_evolutions_leave_the_account_out_unless_asked_for_it(app: Application) -> laravel::Result<()> {
    let _http = client::fake();
    let user = owner().await?;
    let included = holding(&user, AccountType::Checking, 100_000).await?.id.to_string();
    let account = holding(&user, AccountType::Savings, 25_000).await?;
    include(&app, &user, &account, false).await;
    let excluded = account.id.to_string();

    for endpoint in ["net-worth-evolution", "net-worth-daily-evolution"] {
        for (asked, shown) in [
            ("", false),
            ("&include_excluded=0", false),
            ("&include_excluded=1", true),
        ] {
            let response = app
                .get(format!("/api/dashboard/{endpoint}?{MARCH}{asked}"))
                .acting_as(&user)
                .await;
            response.assert_ok();
            let evolution: Value = serde_json::from_str(&response.text())?;

            assert!(evolution["accounts"].get(&included).is_some());
            assert!(evolution["data"][0].get(&included).is_some());
            assert_eq!(
                evolution["accounts"].get(&excluded).is_some(),
                shown,
                "{endpoint}{asked}"
            );
            assert_eq!(
                evolution["data"][0].get(&excluded).is_some(),
                shown,
                "{endpoint}{asked}"
            );
        }
        app.get(format!("/api/dashboard/{endpoint}?{MARCH}&include_excluded=perhaps"))
            .acting_as(&user)
            .header("Accept", "application/json")
            .await
            .assert_status(422);
    }

    Ok(())
}

#[laravel::test]
async fn the_api_and_the_assistant_list_only_the_accounts_left_in(app: Application) -> laravel::Result<()> {
    let _http = client::fake();
    let user = owner().await?;
    let checking = holding(&user, AccountType::Checking, 100_000).await?;
    let card = create!(Account::factory() { user_id: user.id, currency_code: "EUR", r#type: AccountType::CreditCard })
        .await?
        .id;
    let loan = holding(&user, AccountType::Loan, 30_000).await?;
    let left_out = holding(&user, AccountType::Checking, 900_000).await?;
    create!(UserSetting::factory() { user_id: user.id, include_loans_in_net_worth_chart: true }).await?;
    include(&app, &user, &left_out, false).await;

    let report = api_net_worth(&app, &user).await?;
    let mut counts: Vec<(String, bool)> = report["accounts"]
        .as_array()
        .expect("accounts")
        .iter()
        .map(|account| {
            (
                account["id"].as_str().expect("an id").to_owned(),
                account["counts_in_net_worth"].as_bool().expect("a flag"),
            )
        })
        .collect();
    counts.sort();
    let mut expected = vec![
        (checking.id.to_string(), true),
        (card.to_string(), false),
        (loan.id.to_string(), true),
    ];
    expected.sort();

    assert_eq!(report["net_worth"], 70_000);
    assert_eq!(counts, expected);
    let evolution = &mcp_net_worth(&app, &user).await?["evolution"];
    assert!(evolution["accounts"].get(checking.id.to_string()).is_some());
    assert!(!evolution.to_string().contains(&left_out.id.to_string()));

    Ok(())
}

#[laravel::test]
async fn the_dashboard_page_keeps_the_account_and_says_it_is_left_out(app: Application) -> laravel::Result<()> {
    let _http = client::fake();
    app.travel_to("2026-04-10T12:00:00Z".parse::<Timestamp>()?);
    let user = owner().await?;
    let included = holding(&user, AccountType::Checking, 100_000).await?;
    let excluded = holding(&user, AccountType::Savings, 25_000).await?;
    include(&app, &user, &excluded, false).await;

    app.get("/dashboard")
        .acting_as(&user)
        .await
        .assert_ok()
        .assert_inertia()
        .load_deferred_props()
        .await
        .satisfies("netWorthEvolution", |evolution: Value| {
            let account = |account: &Account| evolution["accounts"][account.id.to_string()].clone();

            account(&excluded)["include_in_net_worth"] == json!(false)
                && account(&included).is_object()
                && account(&included)["include_in_net_worth"] != json!(false)
        });

    Ok(())
}

#[laravel::test]
async fn the_switch_is_independent_of_dashboard_visibility(app: Application) -> laravel::Result<()> {
    let user = owner().await?;
    let account = create!(Account::factory() { user_id: user.id, hidden_on_dashboard: true }).await?;

    include(&app, &user, &account, false).await;
    let left_out = fresh(&account).await?;
    assert!(!left_out.include_in_net_worth);
    assert!(left_out.hidden_on_dashboard);

    include(&app, &user, &account, true).await;
    assert!(fresh(&account).await?.include_in_net_worth);

    app.patch(switch(&account))
        .acting_as(&user)
        .from("http://localhost/dashboard")
        .form(Vec::<(&str, &str)>::new())
        .await
        .assert_redirect_back_with_errors(&["include_in_net_worth"]);

    Ok(())
}

#[laravel::test]
async fn a_property_and_its_loan_have_a_switch_each(app: Application) -> laravel::Result<()> {
    let user = owner().await?;
    let loan = create!(Account::factory() { user_id: user.id, r#type: AccountType::Loan }).await?;
    let property = create!(Account::factory() { user_id: user.id, r#type: AccountType::RealEstate }).await?;
    create!(RealEstateDetail::factory() { account_id: property.id, linked_loan_account_id: Some(loan.id) }).await?;

    include(&app, &user, &property, false).await;
    assert!(!fresh(&property).await?.include_in_net_worth);
    assert!(fresh(&loan).await?.include_in_net_worth);

    include(&app, &user, &loan, false).await;
    assert!(!fresh(&property).await?.include_in_net_worth);
    assert!(!fresh(&loan).await?.include_in_net_worth);

    Ok(())
}

#[laravel::test]
async fn nobody_switches_another_users_account(app: Application) -> laravel::Result<()> {
    let user = owner().await?;
    let other = Account::factory().create().await?;

    app.patch(switch(&other))
        .acting_as(&user)
        .json(json!({ "include_in_net_worth": false }))
        .await
        .assert_forbidden();
    assert!(fresh(&other).await?.include_in_net_worth);

    Ok(())
}
