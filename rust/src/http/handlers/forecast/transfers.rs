//! Adjusts one of the usual transfers between the user's accounts, which the forecast learns from
//! their history: stops it, sets its figure or moves it to other accounts, for one month or from it
//! on, and puts it back to what the history says. It only changes the forecast.
//!
//! The transfer is named by the pair of accounts its history is on, looked up among the ones the
//! forecast works out for the user now in the space they are in, so another user's accounts, their
//! own in another space, or a pair they move nothing between, read as a transfer that does not exist.

use laravel::db;
use laravel::prelude::*;
use laravel::str::Uuid;
use serde_json::Value;

use super::scope::{self, MAX_AMOUNT};
use crate::http::handlers::translate;
use crate::http::redirects::back;
use crate::models::concerns::SoftDeletes;
use crate::models::{Account, User};
use crate::rules::{RawInput, attribute, laravel_uuid};
use crate::services::forecast::edit_window;
use crate::services::forecast::transfer_adjustment_writer::{self as writer, AdjustableTransfer, Kept};

const NEW_FROM: &str = "new_from_account_id";
const NEW_TO: &str = "new_to_account_id";

/// The transfer a request names, as it was sent.
struct Named {
    from: String,
    to: String,
    month: String,
}

impl Named {
    fn read(input: &mut RawInput, body: &Value) -> Option<Self> {
        let from = required_text(input, "from_account_id", body);
        let to = required_text(input, "to_account_id", body);
        let month = input
            .required("month", body.get("month"))
            .and_then(|value| scope::month(input, "month", value));

        Some(Self {
            from: from?,
            to: to?,
            month: month?,
        })
    }

    /// The transfer as the history has it: a 404 when the user moves nothing between the two
    /// accounts, a 422 when its month can't change any more.
    async fn find(&self, user: &User, space_id: Uuid) -> laravel::Result<AdjustableTransfer> {
        let pair = laravel_uuid(&self.from).zip(laravel_uuid(&self.to));
        let transfer = match pair {
            Some(pair) => writer::learnt(user, space_id, pair).await?,
            None => None,
        };
        let transfer = transfer.ok_or_else(|| laravel::abort(404))?;

        let mut late = RawInput::default();
        if !edit_window::allows_month(user, &self.month).await? {
            late.reject("month", &translate("This month can no longer be changed."));
        }
        late.validated(Some(()))?;

        Ok(transfer)
    }
}

fn required_text(input: &mut RawInput, field: &str, body: &Value) -> Option<String> {
    let value = input.required(field, body.get(field))?;

    text(input, field, value)
}

fn text(input: &mut RawInput, field: &str, value: &Value) -> Option<String> {
    let text = value.as_str().map(str::to_owned);
    if text.is_none() {
        input.reject(field, &format!("The {} field must be a string.", attribute(field)));
    }

    text
}

/// What the user says about the transfer: its figure (zero stops it; `is_estimate` puts back the
/// one the history gives, from the month on), the accounts it moves between instead (always from the
/// month on, either side on its own), or both.
struct Edit {
    from_here: bool,
    amount: Option<i64>,
    is_estimate: bool,
    new_from: Option<String>,
    new_to: Option<String>,
}

impl Edit {
    fn read(input: &mut RawInput, body: &Value) -> Option<Self> {
        let scope = input
            .required("scope", body.get("scope"))
            .and_then(|value| input.one_of("scope", value, &["month", "from_here"]))
            .map(str::to_owned);
        let is_estimate = body
            .get("estimate")
            .is_some_and(|value| input.boolean("estimate", value).unwrap_or(false));
        let amount = scope::nullable(body, "amount")
            .and_then(|value| scope::integer_between(input, "amount", value, 0, MAX_AMOUNT));
        if is_estimate && scope::nullable(body, "amount").is_some() {
            input.reject("amount", "The amount field is prohibited.");
        }
        let mut account = |field| scope::nullable(body, field).and_then(|value| text(input, field, value));
        let (new_from, new_to) = (account(NEW_FROM), account(NEW_TO));

        Some(Self {
            from_here: scope? == "from_here",
            amount,
            is_estimate,
            new_from,
            new_to,
        })
    }

    /// The sides sent, by field, the destination last.
    fn sent_accounts(&self) -> Vec<(&'static str, &str)> {
        [(NEW_FROM, &self.new_from), (NEW_TO, &self.new_to)]
            .into_iter()
            .filter_map(|(field, id)| Some((field, id.as_deref()?)))
            .collect()
    }

    /// Checks the edit against the transfer. A transfer that follows income takes no figure, since
    /// its amount is a share of each income, and keeps the account its income lands in.
    async fn check(
        &self,
        user: &User,
        space_id: Uuid,
        transfer: &AdjustableTransfer,
        month: &str,
    ) -> laravel::Result<()> {
        let mut input = RawInput::default();
        if self.amount.is_none() && !self.is_estimate && self.sent_accounts().is_empty() {
            input.reject("amount", &translate("There is nothing to change."));
        }
        if transfer.learnt.follows_income() && self.amount.is_some_and(|amount| amount > 0) {
            input.reject(
                "amount",
                &translate(
                    "This transfer follows your income, so it has no amount of its own: stop it or change where it goes.",
                ),
            );
        }
        for (field, message) in self.account_errors(user, space_id, transfer, month).await? {
            input.reject(field, &translate(message));
        }

        Ok(input.validated(Some(()))?)
    }

    /// What is wrong with the accounts sent: each must be one the forecast includes, or one of the
    /// transfer's own two, in the same currency. A side that was not sent stays as it is in force.
    async fn account_errors(
        &self,
        user: &User,
        space_id: Uuid,
        transfer: &AdjustableTransfer,
        month: &str,
    ) -> laravel::Result<Vec<(&'static str, &'static str)>> {
        let sent = self.sent_accounts();
        let Some((last_field, _)) = sent.last() else {
            return Ok(Vec::new());
        };

        let own = transfer.learnt.learnt_pair();
        let mut allowed = scope::included_accounts(user.id, space_id).await?;
        allowed.extend([own.0.to_string(), own.1.to_string()]);
        let currencies: Vec<(Uuid, String)> = Account::query()
            .filter(Account::user_id.eq(user.id) & Account::not_deleted())
            .get()
            .await?
            .into_iter()
            .map(|account| (account.id, account.currency_code))
            .collect();
        let currency_of = |id: &str| {
            currencies
                .iter()
                .find(|(account_id, _)| account_id.to_string() == id)
                .map(|(_, currency)| currency)
        };
        let mut errors = Vec::new();
        for (field, id) in &sent {
            if !allowed.iter().any(|allowed| allowed == id) {
                errors.push((*field, "Choose one of the accounts in your forecast."));
            } else if currency_of(id) != currency_of(&own.0.to_string()) {
                errors.push((*field, "A transfer only moves between accounts in the same currency."));
            }
        }

        let in_force = transfer.accounts_in(month).await?;
        let from = self.new_from.clone().unwrap_or_else(|| in_force.0.to_string());
        let to = self.new_to.clone().unwrap_or_else(|| in_force.1.to_string());
        if from == to && !errors.iter().any(|(field, _)| field == last_field) {
            errors.push((last_field, "Choose two different accounts."));
        }
        if transfer.learnt.follows_income() && from != own.0.to_string() {
            errors.retain(|(field, _)| *field != NEW_FROM);
            errors.push((
                NEW_FROM,
                "This transfer follows the income that lands in its account: only where it goes can change.",
            ));
        }

        Ok(errors)
    }
}

pub async fn store(Authenticated(mut user): Authenticated<User>, request: Request) -> laravel::Result<Redirect> {
    let body = scope::body(&request)?;
    let space_id = user.active_space().await?.id;
    let mut input = RawInput::default();
    let named = Named::read(&mut input, &body);
    let edit = Edit::read(&mut input, &body);
    let (named, edit) = input.validated(named.zip(edit))?;
    let transfer = named.find(&user, space_id).await?;
    edit.check(&user, space_id, &transfer, &named.month).await?;
    let new_from = edit.new_from.as_deref().and_then(laravel_uuid);
    let new_to = edit.new_to.as_deref().and_then(laravel_uuid);

    db::transaction(async |_| {
        if new_from.is_some() || new_to.is_some() {
            transfer.move_sides(&named.month, new_from, new_to).await?;
        }
        if edit.is_estimate {
            transfer.back_to_estimate(&named.month, Kept::Figure).await?;
        } else if let Some(amount) = edit.amount {
            transfer.set_amount(&named.month, edit.from_here, amount).await?;
        }

        Ok(())
    })
    .await?;

    Ok(back(&request))
}

/// Back to the estimate: what the user set from the month on goes.
pub async fn destroy(Authenticated(mut user): Authenticated<User>, request: Request) -> laravel::Result<Redirect> {
    let body = scope::body(&request)?;
    let space_id = user.active_space().await?.id;
    let mut input = RawInput::default();
    let named = Named::read(&mut input, &body);
    let named = input.validated(named)?;
    let transfer = named.find(&user, space_id).await?;

    db::transaction(async |_| transfer.back_to_estimate(&named.month, Kept::Both).await).await?;

    Ok(back(&request))
}
