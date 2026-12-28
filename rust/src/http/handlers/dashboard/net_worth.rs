//! The dashboard's net worth: the total against the previous period, and the chart's evolution.

use laravel::prelude::*;
use serde_json::Value;

use super::validated_period;
use crate::http::handlers::api_v1::input::{ApiInput, Rule, int_value};
use crate::models::User;
use crate::services::net_worth;

/// The net worth at the end of the period and of the previous one, in the user's currency.
pub async fn show(Authenticated(user): Authenticated<User>, request: Request) -> laravel::Result<Json<Value>> {
    let period = validated_period(&ApiInput::query(&request), |_| {})?;

    Ok(Json(net_worth::totals(&user, period).await?))
}

/// The balance of every account in the net worth at the end of each month of the range, `null` where
/// it has no figure. `include_excluded` adds the accounts the user left out.
pub async fn monthly(Authenticated(user): Authenticated<User>, request: Request) -> laravel::Result<Json<Value>> {
    evolution(&user, &request, false).await
}

/// As [`monthly`], a point a day.
pub async fn daily(Authenticated(user): Authenticated<User>, request: Request) -> laravel::Result<Json<Value>> {
    evolution(&user, &request, true).await
}

async fn evolution(user: &User, request: &Request, daily: bool) -> laravel::Result<Json<Value>> {
    let input = ApiInput::query(request);
    let period = validated_period(&input, |validator| {
        validator.field("include_excluded", &[Rule::Sometimes, Rule::Boolean]);
    })?;

    Ok(Json(
        if input.get("include_excluded").is_some_and(|asked| int_value(asked) == 1) {
            net_worth::evolution_with_excluded(user, period, daily, true).await?
        } else {
            net_worth::evolution(user, period, daily, true).await?
        },
    ))
}
