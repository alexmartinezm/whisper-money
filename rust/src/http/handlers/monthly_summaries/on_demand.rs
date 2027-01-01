//! Each step is a request of its own because a freeze is final and an analysis is paid for: neither
//! may follow from opening a page.

use laravel::cache::LockTimeout;
use laravel::inertia;
use laravel::prelude::*;
use laravel::time::ToSpan;
use laravel::time::civil::Date;
use laravel::validation::{InvalidInput, ValidRequest};

use super::owned_by;
use crate::http::redirects::back;
use crate::locale::translate;
use crate::models::{MonthlySummary, User};
use crate::services::ai::client;
use crate::services::monthly_summary::{analysis, has_data_for, readiness, summaries};
use crate::support::dates::year_month;

#[laravel::query]
pub struct MonthQuery {
    period: Option<String>,
}

#[laravel::input]
#[validate(authenticated)]
pub struct FreezeMonth {
    #[validate(required)]
    period: String,
}

pub async fn show(
    Authenticated(user): Authenticated<User>,
    Query(query): Query<MonthQuery>,
) -> laravel::Result<Response> {
    let month = query
        .period
        .as_deref()
        .and_then(month_of)
        .unwrap_or_else(|| last_closed_month(&user));
    if let Some(summary) = summaries::find(&user, month).await? {
        return Ok(to_report(&summary).into_response());
    }

    let state = if !has_closed(&user, month) {
        "open"
    } else if has_data_for(user.id, month).await? {
        "ready"
    } else {
        "empty"
    };

    Ok(inertia::render(
        "monthly-summaries/month",
        inertia::props! {
            period => year_month(month),
            state => state,
        },
    )
    .into_response())
}

pub async fn store(
    Authenticated(mut user): Authenticated<User>,
    input: ValidRequest<FreezeMonth>,
) -> laravel::Result<Redirect> {
    let (form, request) = input.into_parts();
    let Some(month) = month_of(&form.period).filter(|month| has_closed(&user, *month)) else {
        let mut errors = InvalidInput::new();
        errors.add("period", translate("A month can only be analysed once it has ended."));
        return Err(errors.into());
    };

    let complete = readiness::has_activity_after(&user, month).await?;
    let Some(mut summary) = summaries::freeze_on_demand(&mut user, month, complete).await? else {
        return Ok(back(&request).with("error", translate("There is nothing recorded in that month yet.")));
    };
    // An incomplete one stays unpublished, so that asking again once the month settles refreezes it.
    if summary.complete {
        summary.publish().await?;
    }

    Ok(to_report(&summary))
}

pub async fn analyse(
    Authenticated(user): Authenticated<User>,
    mut monthly_summary: MonthlySummary,
    request: Request,
) -> laravel::Result<Redirect> {
    owned_by(&monthly_summary, &user)?;

    let written = match analysis::write(&mut monthly_summary, &user).await {
        Err(error) if client::is_transient(&error) || error.is::<LockTimeout>() => {
            laravel::report(error);
            None
        }
        written => written?,
    };
    if written.is_none() {
        return Ok(back(&request).with(
            "error",
            translate("The analysis could not be written right now. Try again in a moment."),
        ));
    }

    Ok(back(&request))
}

pub(super) async fn pending_month(user: &User, listed: &[MonthlySummary]) -> laravel::Result<Option<String>> {
    let month = last_closed_month(user);
    let period = year_month(month);
    if listed.iter().any(|summary| summary.period == period) || !has_data_for(user.id, month).await? {
        return Ok(None);
    }

    Ok(Some(period))
}

fn to_report(summary: &MonthlySummary) -> Redirect {
    Redirect::to(laravel::url::to(&format!("/summaries/{}", summary.id)))
}

fn month_of(period: &str) -> Option<Date> {
    Date::strptime("%Y-%m-%d", format!("{period}-01"))
        .ok()
        .filter(|month| year_month(*month) == period)
}

fn last_closed_month(user: &User) -> Date {
    user.local_today().first_of_month().saturating_sub(1.month())
}

fn has_closed(user: &User, month: Date) -> bool {
    month < user.local_today().first_of_month()
}
