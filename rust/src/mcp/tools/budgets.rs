//! The tools that write budgets, which hang off the user rather than off a space.

use laravel::str::Uuid;
use serde_json::{Value, json};

use super::planning::shown_budget;
use crate::http::handlers::api_v1::budgets::{
    PERIOD_TYPES, ROLLOVER_TYPES, allocate_period, amount_or_reset_refusal, create_rules, new_budget, period_rules,
    period_with_spending, tracking_refusal, update_rules,
};
use crate::http::handlers::api_v1::input::{Rule, Validator, cast_to_string, int_value};
use crate::http::handlers::boolean_input;
use crate::mcp::tool::{DESTRUCTIVE, Tool, ToolCall, WRITE, refused};
use crate::models::concerns::{Archivable, SoftDeletes};
use crate::models::{Budget, Category, Label};
use crate::rules::laravel_uuid;
use crate::services::budgets::{self, BudgetChanges};

pub static CREATE_BUDGET: Tool = Tool {
    name: "create_budget",
    description: "Create a budget: a spending limit per period over a set of categories and/or labels. Transactions already in range are attached in the background, so spent_amount may still be filling in.",
    arguments: || {
        json!({
            "name": { "type": "string", "description": "Budget name." },
            "allocated_amount": { "type": "integer", "description": "Limit for each period, in the user currency's minor units (50000 = 500.00 EUR, 50000 = 50000 COP)." },
            "period_type": { "type": "string", "enum": PERIOD_TYPES, "description": "How often the budget starts over." },
            "rollover_type": { "type": "string", "enum": ROLLOVER_TYPES, "description": "\"carry_over\" adds what is left to the next period, \"reset\" starts every period at the limit." },
            "period_start_day": { "type": "integer", "minimum": 0, "maximum": 31, "description": "Day the period starts: day of the month (1-31) when monthly, day of the week (0 = Sunday, 6 = Saturday) when weekly or biweekly. Ignored when quarterly or yearly, which follow the calendar." },
            "category_ids": { "type": "array", "items": { "type": "string" }, "description": "Categories to track. Tracking a parent also tracks its children. Call list_categories to see valid ids." },
            "label_ids": { "type": "array", "items": { "type": "string" }, "description": "Labels to track. Call list_labels to see valid ids; archived labels are refused." },
            "is_catch_all": { "type": "boolean", "description": "Track every expense category no other budget tracks. Needs no categories or labels, and only one catch-all budget is allowed." },
        })
    },
    required: &["name", "allocated_amount", "period_type", "rollover_type"],
    respond: |call| Box::pin(create_budget(call)),
    ..WRITE
};

async fn create_budget(call: ToolCall) -> laravel::Result<Value> {
    call.refuse_lists(&["period_type"])?;
    let mut validator = Validator::new(&call.arguments);
    create_rules(&mut validator, &call.arguments);
    validator
        .field("is_catch_all", &[Rule::Sometimes, Rule::Boolean])
        .finish()?;

    let category_ids = own_categories(&call).await?;
    let label_ids = own_labels(&call).await?;
    let is_catch_all = call.arguments.get("is_catch_all").is_some_and(boolean_input);
    let names_some = !category_ids.is_empty() || !label_ids.is_empty();
    if let Some((field, message)) = tracking_refusal(&call.user, is_catch_all, names_some).await? {
        return Err(refused(field, message));
    }

    let budget = budgets::create(
        &call.user,
        new_budget(&call.arguments, is_catch_all)?,
        call.arguments.get("allocated_amount").map_or(0, int_value),
        &category_ids,
        &label_ids,
    )
    .await?;

    Ok(json!({ "budget": shown_budget(&call.user, budget.id).await? }))
}

/// The categories to track. A co-member's row is refused though `list_categories` may show the space
/// it is in.
async fn own_categories(call: &ToolCall) -> laravel::Result<Vec<Uuid>> {
    let (category_ids, sent) = tracked_ids(call, "category_ids")?;
    let own = Category::user_id.eq(call.user.id) & Category::id.is_in(category_ids.clone()) & Category::not_deleted();
    if Category::query().filter(own).count().await? != sent {
        return Err(refused(
            "category_ids",
            "One or more category_ids are not categories you own. Only your own categories can be budgeted.",
        ));
    }

    Ok(category_ids)
}

/// The labels to track, as [`own_categories`].
async fn own_labels(call: &ToolCall) -> laravel::Result<Vec<Uuid>> {
    let (label_ids, sent) = tracked_ids(call, "label_ids")?;
    let own = Label::user_id.eq(call.user.id) & Label::id.is_in(label_ids.clone()) & Label::not_deleted();
    if Label::query().filter(own).count().await? != sent {
        return Err(refused(
            "label_ids",
            "One or more label_ids are not labels you own. Only your own labels can be budgeted.",
        ));
    }

    Ok(label_ids)
}

/// The ids sent in `field` that read as one, and how many were sent.
fn tracked_ids(call: &ToolCall, field: &str) -> laravel::Result<(Vec<Uuid>, u64)> {
    let sent = call.requested_ids(field)?;

    Ok((
        sent.iter().filter_map(|id| laravel_uuid(id)).collect(),
        sent.len() as u64,
    ))
}

pub static UPDATE_BUDGET: Tool = Tool {
    name: "update_budget",
    description: "Rename a budget, change its limit or change the categories and labels it tracks; only the fields you pass are changed. A tracking change keeps closed periods as they were and recalculates the period in progress in the background. A new limit keeps the one-off amount of a period that has one: to change a single period, use update_budget_period. Its period length, start day and rollover are fixed — delete and recreate it to change those.",
    arguments: || {
        json!({
            "budget_id": { "type": "string", "description": "Id of the budget to edit. Call list_budgets to see valid ids." },
            "name": { "type": "string", "description": "New budget name." },
            "allocated_amount": { "type": "integer", "description": "New limit per period, in the user currency's minor units. Applies to the period in progress and every future one." },
            "category_ids": { "type": "array", "items": { "type": "string" }, "description": "Replacement set of tracked categories: the ones left out stop being tracked. Call list_categories to see valid ids." },
            "label_ids": { "type": "array", "items": { "type": "string" }, "description": "Replacement set of tracked labels. A label the budget already tracks can stay once archived; adding another archived label is refused. Call list_labels to see valid ids." },
        })
    },
    required: &["budget_id"],
    respond: |call| Box::pin(update_budget(call)),
    ..DESTRUCTIVE
};

async fn update_budget(call: ToolCall) -> laravel::Result<Value> {
    let mut validator = Validator::new(&call.arguments);
    update_rules(&mut validator);
    validator.finish()?;

    let mut budget = budget(&call).await?;
    refuse_archived(&call, &budget)?;
    let category_ids = if sends(&call, "category_ids") {
        Some(own_categories(&call).await?)
    } else {
        None
    };
    let label_ids = if sends(&call, "label_ids") {
        Some(own_labels(&call).await?)
    } else {
        None
    };
    budgets::update(
        &mut budget,
        BudgetChanges {
            name: call.arguments.text("name").map(str::to_owned),
            category_ids,
            label_ids,
            ..BudgetChanges::default()
        },
        call.arguments.get("allocated_amount").map(int_value),
    )
    .await?;

    Ok(json!({ "budget": shown_budget(&call.user, budget.id).await? }))
}

fn refuse_archived(call: &ToolCall, budget: &Budget) -> laravel::Result<()> {
    if budget.is_archived() {
        let message = format!(
            "Budget {} is archived and can no longer be changed. Archiving cannot be undone.",
            call.arguments.get("budget_id").map(cast_to_string).unwrap_or_default()
        );

        return Err(refused("budget_id", message));
    }

    Ok(())
}

fn sends(call: &ToolCall, field: &str) -> bool {
    call.arguments.get(field).is_some_and(|value| !value.is_null())
}

pub static UPDATE_BUDGET_PERIOD: Tool = Tool {
    name: "update_budget_period",
    description: "Set the limit of a single budget period, the one in progress or a future one up to 12 months ahead, and leave every other period as it is. Use it for a one-off month such as an extraordinary expense; use update_budget to change the regular limit, which keeps one-off amounts. Pass reset: true instead of an amount to put the period back on the regular limit.",
    arguments: || {
        json!({
            "budget_id": { "type": "string", "description": "Id of the budget to edit. Call list_budgets to see valid ids." },
            "date": { "type": "string", "description": "Any date inside the period to change, as YYYY-MM-DD. For a monthly budget starting on day 1, any day of that month (e.g. 2026-12-01). Closed periods cannot change." },
            "allocated_amount": { "type": "integer", "minimum": 0, "description": "Limit for that period only, in the user currency's minor units. Required unless reset is true." },
            "reset": { "type": "boolean", "description": "Set true, without allocated_amount, to drop the period's one-off amount and put it back on the regular limit." },
        })
    },
    required: &["budget_id", "date"],
    respond: |call| Box::pin(update_budget_period(call)),
    ..DESTRUCTIVE
};

async fn update_budget_period(call: ToolCall) -> laravel::Result<Value> {
    let mut validator = Validator::new(&call.arguments);
    period_rules(&mut validator);
    validator.finish()?;
    if let Some((field, message)) = amount_or_reset_refusal(&call.arguments) {
        return Err(refused(&field, message));
    }

    let mut budget = budget(&call).await?;
    refuse_archived(&call, &budget)?;
    let allocation = allocate_period(&mut budget, &call.arguments).await?;

    Ok(json!({
        "budget": shown_budget(&call.user, budget.id).await?,
        "period": period_with_spending(&allocation.period).await?,
        "following_period": period_with_spending(&allocation.following).await?,
    }))
}

pub static DELETE_BUDGET: Tool = Tool {
    name: "delete_budget",
    description: "Delete a budget, with its periods and their spending history. The transactions themselves are untouched — only the budget that was watching them goes away.",
    arguments: || json!({ "budget_id": { "type": "string", "description": "Id of the budget to delete. Call list_budgets to see valid ids." } }),
    required: &["budget_id"],
    respond: |call| Box::pin(delete_budget(call)),
    ..DESTRUCTIVE
};

/// An archived budget can't change, but it can still be thrown away.
async fn delete_budget(call: ToolCall) -> laravel::Result<Value> {
    let mut budget = budget(&call).await?;
    budgets::delete(&mut budget).await?;

    Ok(json!({ "deleted": true, "id": budget.id }))
}

/// The caller's own budget `budget_id` names, archived or not.
async fn budget(call: &ToolCall) -> laravel::Result<Budget> {
    call.refuse_lists(&["budget_id"])?;
    let id = call.arguments.get("budget_id").map(cast_to_string).unwrap_or_default();
    let found = match laravel_uuid(&id) {
        Some(id) => {
            Budget::query()
                .filter(Budget::user_id.eq(call.user.id) & Budget::id.eq(id) & Budget::not_deleted())
                .first()
                .await?
        }
        None => None,
    };

    found.ok_or_else(|| {
        refused(
            "budget_id",
            format!("No budget with id {id}. Call list_budgets to see valid ids."),
        )
    })
}
