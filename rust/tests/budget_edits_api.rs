//! Changing what a budget tracks and one period's amount, through `/api/v1/budgets` and the MCP
//! tools.

use app::models::{Budget, BudgetPeriod, BudgetTransaction, Category, Label, PersonalAccessToken, Transaction, User};
use laravel::model::create;
use laravel::testing::prelude::*;
use laravel::time::Timestamp;
use laravel::time::civil::date;
use serde_json::{Value, json};

use crate::mcp::{call_with, text};

/// 15 October 2026, with a monthly budget of 500.00 that has 320.50 spent.
async fn groceries(app: &Application) -> laravel::Result<(User, Budget)> {
    app.travel_to("2026-10-15T12:00:00Z".parse::<Timestamp>()?);
    let user = User::factory().create().await?;
    let budget = create!(Budget::factory().monthly() { user_id: user.id, period_start_day: Some(1) }).await?;
    budget
        .categories()
        .attach(create!(Category::factory() { user_id: user.id }).await?.id)
        .await?;
    let period = create!(BudgetPeriod::factory() {
        budget_id: budget.id,
        start_date: date(2026, 10, 1),
        end_date: date(2026, 10, 31),
        allocated_amount: 50_000,
    })
    .await?;
    let transaction = create!(Transaction::factory() { user_id: user.id }).await?;
    create!(BudgetTransaction::factory() {
        transaction_id: transaction.id,
        budget_period_id: period.id,
        amount: 32_050,
    })
    .await?;

    Ok((user, budget))
}

async fn bearer(user: &User, abilities: &[&str]) -> laravel::Result<String> {
    let abilities = abilities.iter().map(ToString::to_string).collect();
    let (_, plain) = PersonalAccessToken::issue(user, "api", abilities, None).await?;

    Ok(format!("Bearer {plain}"))
}

const WRITER: [&str; 2] = ["api:read", "api:write"];

async fn amounts(budget: &Budget) -> laravel::Result<Vec<i64>> {
    budget
        .periods()
        .order_by(BudgetPeriod::start_date)
        .pluck(BudgetPeriod::allocated_amount)
        .await
}

#[laravel::test]
async fn the_api_sets_one_period_and_puts_it_back(app: Application) -> laravel::Result<()> {
    let (user, budget) = groceries(&app).await?;
    let bearer = bearer(&user, &WRITER).await?;
    let url = format!("/api/v1/budgets/{}", budget.id);
    let patch = async |url: &str, body: Value| app.patch(url).header("authorization", &bearer).json(body).await;
    let period_url = format!("{url}/period");

    patch(&period_url, json!({ "date": "2026-10-20", "allocated_amount": 90_000 }))
        .await
        .assert_ok()
        .assert_json_path("data.budget.id", json!(budget.id))
        .assert_json_path("data.budget.current_period.allocated_amount", json!(90_000))
        .assert_json_path("data.period.start_date", json!("2026-10-01"))
        .assert_json_path("data.period.allocated_amount", json!(90_000))
        .assert_json_path("data.period.is_one_off", json!(true))
        .assert_json_path("data.period.regular_allocated_amount", json!(50_000))
        .assert_json_path("data.period.available_amount", json!(90_000))
        .assert_json_path("data.period.remaining_amount", json!(57_950))
        .assert_json_path("data.period.status", json!("on_track"))
        .assert_json_path("data.following_period.start_date", json!("2026-11-01"))
        .assert_json_path("data.following_period.allocated_amount", json!(50_000))
        .assert_json_path("data.following_period.is_one_off", json!(false));

    patch(&url, json!({ "allocated_amount": 60_000 }))
        .await
        .assert_ok()
        .assert_json_path("data.current_period.allocated_amount", json!(90_000))
        .assert_json_path("data.current_period.regular_allocated_amount", json!(60_000));
    assert_eq!(amounts(&budget).await?, [90_000, 60_000]);

    patch(&period_url, json!({ "date": "2026-10-01", "reset": true }))
        .await
        .assert_ok()
        .assert_json_path("data.period.allocated_amount", json!(60_000))
        .assert_json_path("data.period.is_one_off", json!(false));

    Ok(())
}

#[laravel::test]
async fn the_api_refuses_a_period_it_cannot_set(app: Application) -> laravel::Result<()> {
    let (user, budget) = groceries(&app).await?;
    let writer = bearer(&user, &WRITER).await?;
    let url = format!("/api/v1/budgets/{}/period", budget.id);
    let either = "Pass either allocated_amount or reset: true.";

    for (body, field, message) in [
        (
            json!({ "date": "2026-09-30", "allocated_amount": 1 }),
            "date",
            "That period has already closed; only the period in progress and future ones can change.",
        ),
        (
            json!({ "date": "2027-11-01", "allocated_amount": 1 }),
            "date",
            "A one-off allocation can be set at most 12 months ahead.",
        ),
        (json!({ "date": "2026-10-20" }), "allocated_amount", either),
        (
            json!({ "date": "2026-10-20", "allocated_amount": 1, "reset": true }),
            "allocated_amount",
            either,
        ),
        (json!({ "allocated_amount": 1 }), "date", "The date field is required."),
        (
            json!({ "date": "2026-02-31", "allocated_amount": 1 }),
            "date",
            "The date field must match the format Y-m-d.",
        ),
        (
            json!({ "date": ["2026-10-20"], "allocated_amount": 1 }),
            "date",
            "The date field must match the format Y-m-d.",
        ),
        (
            json!({ "date": "2026-10-20", "allocated_amount": -1 }),
            "allocated_amount",
            "The allocated amount field must be at least 0.",
        ),
    ] {
        app.patch(&url)
            .header("authorization", &writer)
            .json(body)
            .await
            .assert_status(422)
            .assert_json_path(&format!("errors.{field}.0"), json!(message));
    }
    for (body, field) in [
        (
            json!({ "date": "2026-10-20", "allocated_amount": Budget::MAX_ALLOCATED_AMOUNT + 1 }),
            "allocated_amount",
        ),
        (
            json!({ "date": "2026-10-20", "allocated_amount": 1, "note": "x" }),
            "note",
        ),
    ] {
        let refused = app.patch(&url).header("authorization", &writer).json(body).await;
        refused.assert_status(422);
        assert!(refused.json()["errors"][field].is_array(), "{field}");
    }
    assert_eq!(amounts(&budget).await?, [50_000]);

    let body = json!({ "date": "2026-10-20", "allocated_amount": 1 });
    let archived = create!(Budget::factory().archived() { user_id: user.id }).await?;
    let refused = app
        .patch(format!("/api/v1/budgets/{}/period", archived.id))
        .header("authorization", &writer)
        .json(body.clone())
        .await;
    refused.assert_status(422);
    assert!(refused.json()["errors"]["budget"].is_array());
    let theirs = Budget::factory().create().await?;
    app.patch(format!("/api/v1/budgets/{}/period", theirs.id))
        .header("authorization", &writer)
        .json(body.clone())
        .await
        .assert_not_found();
    app.patch(&url)
        .header("authorization", &bearer(&user, &["api:read"]).await?)
        .json(body)
        .await
        .assert_forbidden();

    Ok(())
}

#[laravel::test]
async fn the_api_replaces_what_a_budget_tracks(app: Application) -> laravel::Result<()> {
    let (user, budget) = groceries(&app).await?;
    let _queue = laravel::queue::fake();
    let bearer = bearer(&user, &WRITER).await?;
    let dining = create!(Category::factory() { user_id: user.id, name: "Dining" }).await?;
    let label = create!(Label::factory() { user_id: user.id }).await?;
    let theirs = Category::factory().create().await?;
    let patch = async |id: laravel::str::Uuid, body: Value| {
        app.patch(format!("/api/v1/budgets/{id}"))
            .header("authorization", &bearer)
            .json(body)
            .await
    };

    patch(budget.id, json!({ "category_ids": [dining.id] }))
        .await
        .assert_ok()
        .assert_json_path("data.categories", json!([{ "id": dining.id, "name": "Dining" }]))
        .assert_json_path("data.current_period.processing_historical", json!(true));
    patch(budget.id, json!({ "label_ids": [label.id] }))
        .await
        .assert_ok()
        .assert_json_path("data.categories.0.id", json!(dining.id))
        .assert_json_path("data.labels.0.id", json!(label.id));
    patch(budget.id, json!({ "category_ids": [], "label_ids": [] }))
        .await
        .assert_status(422)
        .assert_json_path(
            "errors.selection.0",
            json!("You must select at least one category or label."),
        );
    let refused = patch(budget.id, json!({ "category_ids": [theirs.id] })).await;
    refused.assert_status(422);
    assert!(refused.json()["errors"]["category_ids.0"].is_array());

    let catch_all = create!(Budget::factory().monthly().catch_all() { user_id: user.id }).await?;
    patch(catch_all.id, json!({ "category_ids": [dining.id] }))
        .await
        .assert_status(422)
        .assert_json_path(
            "errors.tracking.0",
            json!("A catch-all budget cannot have categories or labels."),
        );

    Ok(())
}

async fn tool(app: &Application, user: &User, name: &str, arguments: Value) -> laravel::Result<Value> {
    call_with(
        app,
        user,
        &["mcp:read", "mcp:write"],
        json!({ "name": name, "arguments": arguments }),
    )
    .await
}

fn answer(result: &Value) -> Value {
    assert_eq!(result["isError"], false, "{result}");

    serde_json::from_str(text(result)).expect("JSON")
}

#[laravel::test]
async fn the_mcp_sets_one_period_and_puts_it_back(app: Application) -> laravel::Result<()> {
    let (user, budget) = groceries(&app).await?;
    let set = json!({ "budget_id": budget.id, "date": "2026-11-01", "allocated_amount": 70_000 });

    let answered = answer(&tool(&app, &user, "update_budget_period", set).await?);
    assert_eq!(answered["budget"]["id"], json!(budget.id));
    assert_eq!(answered["period"]["allocated_amount"], 70_000);
    assert_eq!(answered["period"]["is_one_off"], true);
    assert_eq!(answered["following_period"]["start_date"], "2026-12-01");

    let regular = json!({ "budget_id": budget.id, "allocated_amount": 55_000 });
    answer(&tool(&app, &user, "update_budget", regular).await?);
    assert_eq!(amounts(&budget).await?, [55_000, 70_000, 55_000]);

    let reset = json!({ "budget_id": budget.id, "date": "2026-11-30", "reset": true });
    let answered = answer(&tool(&app, &user, "update_budget_period", reset).await?);
    assert_eq!(answered["period"]["allocated_amount"], 55_000);
    assert_eq!(answered["period"]["is_one_off"], false);

    let theirs = Budget::factory().create().await?;
    for (refused, why) in [
        (
            json!({ "budget_id": budget.id, "date": "2026-10-01" }),
            "Pass either allocated_amount or reset: true.",
        ),
        (
            json!({ "budget_id": budget.id, "date": "2026-10-01", "allocated_amount": 1, "reset": true }),
            "Pass either allocated_amount or reset: true.",
        ),
        (
            json!({ "budget_id": budget.id, "date": "2026-09-10", "allocated_amount": 1 }),
            "already closed",
        ),
        (
            json!({ "budget_id": budget.id, "date": "01/10/2026", "allocated_amount": 1 }),
            "Y-m-d",
        ),
        (
            json!({ "budget_id": theirs.id, "date": "2026-10-01", "allocated_amount": 1 }),
            "No budget with id",
        ),
    ] {
        let result = tool(&app, &user, "update_budget_period", refused).await?;
        assert_eq!(result["isError"], true, "{why}");
        assert!(text(&result).contains(why), "{result}");
    }
    assert_eq!(amounts(&budget).await?, [55_000, 55_000, 55_000]);

    Ok(())
}

#[laravel::test]
async fn the_mcp_replaces_what_a_budget_tracks(app: Application) -> laravel::Result<()> {
    let (user, budget) = groceries(&app).await?;
    let category = create!(Category::factory() { user_id: user.id }).await?;
    let label = create!(Label::factory() { user_id: user.id }).await?;
    let theirs = Category::factory().create().await?;
    let update = async |arguments| tool(&app, &user, "update_budget", arguments).await;

    let both = json!({ "budget_id": budget.id, "category_ids": [category.id], "label_ids": [label.id] });
    let answered = answer(&update(both).await?);
    assert_eq!(answered["budget"]["categories"][0]["id"], json!(category.id));
    assert_eq!(answered["budget"]["labels"][0]["id"], json!(label.id));

    // What is left out stays.
    let answered = answer(&update(json!({ "budget_id": budget.id, "category_ids": [] })).await?);
    assert_eq!(answered["budget"]["categories"], json!([]));
    assert_eq!(answered["budget"]["labels"][0]["id"], json!(label.id));

    let refused = update(json!({ "budget_id": budget.id, "category_ids": [theirs.id] })).await?;
    assert_eq!(refused["isError"], true);
    let refused = update(json!({ "budget_id": budget.id, "label_ids": [] })).await?;
    assert_eq!(text(&refused), "You must select at least one category or label.");

    Ok(())
}
