use app::enums::BudgetExpenseType;
use app::models::{Budget, BudgetPeriod, Category, User};
use laravel::db;
use laravel::model::create;
use laravel::testing::prelude::*;
use laravel::time::Timestamp;
use laravel::time::civil::{Date, date};
use serde_json::{Value, json};

use crate::mcp::{call_with, text};
use crate::support::QueryLog;

async fn call(app: &Application, user: &User, name: &str, arguments: Value) -> laravel::Result<Value> {
    call_with(
        app,
        user,
        &["mcp:read", "mcp:write"],
        json!({ "name": name, "arguments": arguments }),
    )
    .await
}

async fn answer(app: &Application, user: &User, name: &str, arguments: Value) -> laravel::Result<Value> {
    let result = call(app, user, name, arguments).await?;
    assert_eq!(result["isError"], false, "{result}");

    Ok(serde_json::from_str(text(&result))?)
}

async fn period(budget: &Budget, start_date: Date, end_date: Date) -> laravel::Result<BudgetPeriod> {
    create!(BudgetPeriod::factory() { budget_id: budget.id, start_date, end_date, allocated_amount: 50_000 }).await
}

async fn october_budget(user: &User) -> laravel::Result<Budget> {
    let budget = create!(Budget::factory().monthly() { user_id: user.id, period_start_day: Some(1) }).await?;
    period(&budget, date(2026, 10, 1), date(2026, 10, 31)).await?;

    Ok(budget)
}

fn new_budget(more: &Value) -> Value {
    let mut arguments = json!({
        "name": "Rent",
        "allocated_amount": 50_000,
        "period_type": "monthly",
        "period_start_day": 1,
        "rollover_type": "reset",
    });
    for (field, value) in more.as_object().expect("an object") {
        arguments[field] = value.clone();
    }

    arguments
}

#[laravel::test]
async fn it_lists_the_next_period_with_its_one_off_amount(app: Application) -> laravel::Result<()> {
    app.travel_to("2026-10-15T12:00:00Z".parse::<Timestamp>()?);
    let user = User::factory().create().await?;
    let budget = october_budget(&user).await?;
    let set = json!({ "budget_id": budget.id, "date": "2026-11-10", "allocated_amount": 90_000 });
    let written = answer(&app, &user, "update_budget_period", set).await?;

    let listed = answer(&app, &user, "list_budgets", json!({})).await?;

    assert_eq!(listed["as_of"], "2026-10-15");
    let row = &listed["budgets"][0];
    let november = budget
        .periods()
        .filter(BudgetPeriod::start_date.eq(date(2026, 11, 1)))
        .first_or_fail()
        .await?;
    assert_eq!(
        row["next_period"],
        json!({
            "id": november.id,
            "start_date": "2026-11-01",
            "end_date": "2026-11-30",
            "allocated_amount": 90_000,
            "is_one_off": true,
            "regular_allocated_amount": 50_000,
        })
    );
    assert_eq!(row["current_period"]["start_date"], "2026-10-01");
    assert_eq!(row["updated_at"], "2026-10-15T12:00:00.000000Z");
    assert_eq!(written["budget"], *row);

    Ok(())
}

#[laravel::test]
async fn it_follows_the_owners_today(app: Application) -> laravel::Result<()> {
    app.travel_to("2026-10-31T23:30:00Z".parse::<Timestamp>()?);
    let madrid = create!(User::factory() { timezone: "Europe/Madrid" }).await?;
    let new_york = create!(User::factory() { timezone: "America/New_York" }).await?;

    for (user, as_of, next) in [
        (madrid, "2026-11-01", json!("2026-12-01")),
        (new_york, "2026-10-31", json!("2026-11-01")),
    ] {
        let budget = october_budget(&user).await?;
        period(&budget, date(2026, 11, 1), date(2026, 11, 30)).await?;
        period(&budget, date(2026, 12, 1), date(2026, 12, 31)).await?;

        let listed = answer(&app, &user, "list_budgets", json!({})).await?;

        assert_eq!(listed["as_of"], as_of);
        assert_eq!(listed["budgets"][0]["next_period"]["start_date"], next);
    }

    Ok(())
}

#[laravel::test]
async fn it_skips_no_period_when_the_owners_day_ends_mid_answer(app: Application) -> laravel::Result<()> {
    let before_midnight = "2026-10-31T23:59:59Z".parse::<Timestamp>()?;
    let after_midnight = "2026-11-01T00:00:01Z".parse::<Timestamp>()?;
    app.travel_to(before_midnight);
    let user = create!(User::factory() { timezone: "UTC" }).await?;
    let budget = october_budget(&user).await?;
    period(&budget, date(2026, 11, 1), date(2026, 11, 30)).await?;
    period(&budget, date(2026, 12, 1), date(2026, 12, 31)).await?;
    let clock = app.clone();
    db::listen(move |query| {
        if query.sql.contains("from `budget_transactions`") {
            clock.travel_to(after_midnight);
        }
    });

    let listed = answer(&app, &user, "list_budgets", json!({})).await?;
    assert_eq!(laravel::now().timestamp(), after_midnight);
    app.travel_to(before_midnight);
    let rename = json!({ "budget_id": budget.id, "name": "Rent" });
    let updated = answer(&app, &user, "update_budget", rename).await?;
    assert_eq!(laravel::now().timestamp(), after_midnight);

    let starts = |row: &Value| ["current_period", "next_period"].map(|period| row[period]["start_date"].clone());
    let shown = [
        listed["as_of"].clone(),
        json!(starts(&listed["budgets"][0])),
        json!(starts(&updated["budget"])),
    ];
    let october_then_november = json!(["2026-10-01", "2026-11-01"]);
    assert_eq!(
        shown,
        [
            json!("2026-10-31"),
            october_then_november.clone(),
            october_then_november
        ]
    );

    Ok(())
}

#[laravel::test]
async fn it_does_not_materialize_periods_while_listing_budgets(app: Application) -> laravel::Result<()> {
    app.travel_to("2026-10-15T12:00:00Z".parse::<Timestamp>()?);
    let user = User::factory().create().await?;
    let budget = october_budget(&user).await?;

    let listed = answer(&app, &user, "list_budgets", json!({})).await?;

    let row = listed["budgets"][0].as_object().expect("a budget");
    assert_eq!(row.get("next_period"), Some(&Value::Null));
    assert_eq!(budget.periods().count().await?, 1);

    Ok(())
}

#[laravel::test]
async fn it_lists_more_budgets_with_the_same_queries(app: Application) -> laravel::Result<()> {
    app.travel_to("2026-10-15T12:00:00Z".parse::<Timestamp>()?);
    let user = User::factory().create().await?;
    let queries = QueryLog::start();
    let mut counts = Vec::new();

    for _ in 0..3 {
        let budget = october_budget(&user).await?;
        period(&budget, date(2026, 11, 1), date(2026, 11, 30)).await?;
        queries.take();
        answer(&app, &user, "list_budgets", json!({})).await?;
        counts.push(queries.take().len());
    }

    assert_eq!(counts[1], counts[2], "{counts:?}");

    Ok(())
}

#[laravel::test]
async fn it_creates_a_budget_with_the_expense_type_sent_variable_by_default(app: Application) -> laravel::Result<()> {
    let user = User::factory().create().await?;
    let category = create!(Category::factory() { user_id: user.id }).await?;

    for (more, expected) in [
        (json!({ "expense_type": "fixed" }), "fixed"),
        (json!({ "expense_type": "variable" }), "variable"),
        (json!({}), "variable"),
    ] {
        let mut arguments = new_budget(&more);
        arguments["category_ids"] = json!([category.id]);
        let created = answer(&app, &user, "create_budget", arguments).await?;

        assert_eq!(created["budget"]["expense_type"], expected, "{more}");
    }
    let listed = answer(&app, &user, "list_budgets", json!({})).await?;
    let mut kinds: Vec<&Value> = listed["budgets"]
        .as_array()
        .expect("budgets")
        .iter()
        .map(|budget| &budget["expense_type"])
        .collect();
    kinds.sort_by_key(ToString::to_string);
    assert_eq!(kinds, ["fixed", "variable", "variable"]);

    Ok(())
}

#[laravel::test]
async fn it_keeps_a_catch_all_budget_variable_whatever_expense_type_is_sent(app: Application) -> laravel::Result<()> {
    let user = User::factory().create().await?;
    let arguments = new_budget(&json!({ "is_catch_all": true, "expense_type": "fixed" }));

    let created = answer(&app, &user, "create_budget", arguments).await?;
    assert_eq!(created["budget"]["expense_type"], "variable");

    let edit = json!({ "budget_id": created["budget"]["id"], "expense_type": "fixed" });
    let updated = answer(&app, &user, "update_budget", edit).await?;
    assert_eq!(updated["budget"]["expense_type"], "variable");

    Ok(())
}

#[laravel::test]
async fn it_changes_only_the_expense_type_and_other_edits_keep_it(app: Application) -> laravel::Result<()> {
    app.travel_to("2026-10-15T12:00:00Z".parse::<Timestamp>()?);
    let user = User::factory().create().await?;
    let budget = october_budget(&user).await?;
    let category = create!(Category::factory() { user_id: user.id }).await?;

    let edit = json!({ "budget_id": budget.id, "expense_type": "fixed" });
    let updated = answer(&app, &user, "update_budget", edit).await?;
    assert_eq!(updated["budget"]["expense_type"], "fixed");
    assert_eq!(updated["budget"]["name"], json!(budget.name));
    assert_eq!(updated["budget"]["current_period"]["allocated_amount"], 50_000);

    let edit = json!({ "budget_id": budget.id, "allocated_amount": 60_000, "category_ids": [category.id] });
    let updated = answer(&app, &user, "update_budget", edit).await?;
    assert_eq!(updated["budget"]["expense_type"], "fixed");
    assert_eq!(updated["budget"]["current_period"]["allocated_amount"], 60_000);

    Ok(())
}

#[laravel::test]
async fn it_rejects_an_unknown_expense_type(app: Application) -> laravel::Result<()> {
    let user = User::factory().create().await?;
    let budget = create!(Budget::factory().monthly() { user_id: user.id }).await?;
    let category = create!(Category::factory() { user_id: user.id }).await?;
    let mut created = new_budget(&json!({ "expense_type": "occasional" }));
    created["category_ids"] = json!([category.id]);

    for (tool, arguments) in [
        (
            "update_budget",
            json!({ "budget_id": budget.id, "expense_type": "occasional" }),
        ),
        ("create_budget", created),
    ] {
        let refused = call(&app, &user, tool, arguments).await?;

        assert_eq!(refused["isError"], true, "{tool}");
        assert_eq!(text(&refused), "The selected expense type is invalid.", "{tool}");
    }
    let kept = budget.fresh().await?.expect("the budget");
    assert_eq!(kept.expense_type, BudgetExpenseType::Variable);
    assert_eq!(Budget::query().filter(Budget::user_id.eq(user.id)).count().await?, 1);

    Ok(())
}
