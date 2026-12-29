//! Where the bank sends the user back.
//!
//! Deliberately unauthenticated: an iOS PWA hands the bank's redirect to Safari, where the app's
//! session does not exist, so the connection is resolved from the state token Enable Banking echoes
//! back. iOS may also deliver the return URL to both the app and Safari: the context that did not
//! run the SCA reports `access_denied` and soft-deletes the connection the other is still
//! authorizing. So the callback whose code the provider accepts wins whatever the arrival order,
//! and completing burns the state token, which keeps a finished connection out of a second
//! callback's reach.

use laravel::auth::Auth;
use laravel::inertia::{self, props};
use laravel::prelude::*;
use serde_json::{Map, Value};
use url::form_urlencoded;

use super::account_mapping::SYNCED_ELSEWHERE;
use crate::actions::bank_sessions::{
    Reconnect, burn_state_token, close_when_synced_elsewhere, close_without_accounts, park_accounts, reconnect,
    restore, revoke_unclaimed_session, without_text,
};
use crate::actions::open_banking::{create_accounts_from_pending, repoint_sibling_connections};
use crate::enums::{BankingConnectionStatus, BankingSyncTrigger};
use crate::http::middleware::current_language;
use crate::jobs::banking::SyncBankingConnectionJob;
use crate::locale::{Translations, translate};
use crate::models::concerns::SoftDeletes;
use crate::models::{Account, BankingConnection, User, WRONG_LOGIN_ERROR};
use crate::rules::trimmed_input;
use crate::services::banking::enable_banking::{EnableBankingProvider, ExchangedSession};
use crate::services::banking::session_accounts::{self, SessionShape};
use crate::support::loose_casts;
use crate::support::strings::rawurlencode;

const RECONNECTED: &str = "Bank account reconnected successfully.";
const NOT_COMPLETED: &str = "We could not complete the connection with your bank. Please try again later.";
const NO_ACCOUNTS_SHARED: &str = ":bank did not share any accounts through open banking. Not every account type is available this way — contact us if yours should be.";
const ACCOUNTS_UNLINKED: &str = "{1}Reconnected, but :count account no longer syncs. Review it in Synced accounts.|[2,*]Reconnected, but :count accounts no longer sync. Review them in Synced accounts.";

/// Where a finished callback sends the user, and what it tells them.
struct Finish {
    path: String,
    flash: Option<(&'static str, String)>,
    bank: Option<String>,
}

pub async fn show(auth: Auth<User>, request: Request) -> laravel::Result<Response> {
    let query = query_input(&request);
    let mut connection = connection_from_state(query.get("state")).await?;
    let signed_in: Option<User> = auth.user().await?;

    // Refused before the code is exchanged, leaving the connection as it was. Nobody signed in is not
    // refused for that: the state token is all Safari has when a PWA hands it the redirect.
    if let (Some(connection), Some(signed_in)) = (&connection, &signed_in)
        && signed_in.id != connection.user_id
    {
        // Presence only: the state token and the code are credentials.
        tracing::warn!(
            connection_id = %connection.id,
            has_state = query.contains_key("state"),
            has_code = query.contains_key("code"),
            "EnableBanking callback does not belong to the signed-in user"
        );
        let message = translate(
            "This bank connection was started from a different account. Sign in with that account and connect the bank again.",
        );

        return finish_with_error(signed_in, message, None).respond(true);
    }

    let owner = match &connection {
        Some(connection) => {
            User::query()
                .filter(User::id.eq(connection.user_id) & User::not_deleted())
                .first()
                .await?
        }
        None => None,
    };
    let Some(user) = owner.or_else(|| signed_in.clone()) else {
        // Presence only: the state token and the code are credentials.
        tracing::warn!(
            has_state = query.contains_key("state"),
            has_code = query.contains_key("code"),
            "EnableBanking callback could not be attributed to a user"
        );

        return Ok(Redirect::to(laravel::url::to("/login"))
            .with(
                "error",
                translate("Please log back in to finish connecting your bank account."),
            )
            .into_response());
    };
    let signed_in = signed_in.is_some();

    if query.contains_key("error") {
        let finish = authorization_error(&query, &user, connection.as_mut()).await?;
        return finish.respond(signed_in);
    }

    let Some(code) = query.get("code").and_then(Value::as_str).filter(|code| is_truthy(code)) else {
        return finish_with_error(&user, "No authorization code received.".to_owned(), connection.as_ref())
            .respond(signed_in);
    };

    let Some(exchanged) = create_session(code, connection.as_mut()).await? else {
        return finish_with_error(
            &user,
            "Failed to connect to your bank. Please try again.".to_owned(),
            connection.as_ref(),
        )
        .respond(signed_in);
    };

    if connection.is_none() {
        connection = pending_connection_for_session(&user, &exchanged.session).await?;
    }
    let Some(mut connection) = connection else {
        return finish_with_error(&user, "No pending connection found.".to_owned(), None).respond(signed_in);
    };

    // Undo the cancellation an orphaned context sent while the user was still at their bank.
    if connection.deleted_at.is_some() {
        restore(&connection).await?;
    }

    let finish = if connection.accounts().exists().await? {
        complete_reconnect(&user, &mut connection, &exchanged.session).await
    } else if session_accounts::listed(&exchanged.session).is_empty() {
        finish_without_accounts(&user, &mut connection, &exchanged).await?
    } else {
        complete_first_connection(&user, &mut connection, &exchanged.session).await?
    };

    finish.respond(signed_in)
}

/// The query string as the `web` group's middleware leave it: trimmed, blanks `null`, and a
/// `key[]` an array, which is no code or state.
fn query_input(request: &Request) -> Map<String, Value> {
    let mut input = Map::new();
    for (key, value) in form_urlencoded::parse(request.uri().query().unwrap_or_default().as_bytes()) {
        match key.split_once('[') {
            Some((name, _)) => {
                input.insert(name.to_owned(), Value::Array(vec![Value::String(value.into_owned())]));
            }
            None => {
                input.insert(key.into_owned(), trimmed_input(Value::String(value.into_owned())));
            }
        }
    }

    input
}

/// The connection the state token names, trashed ones included: a cancelled attempt is exactly
/// what the winner of the race lands on. The token is unique, so this stays single-valued.
async fn connection_from_state(state: Option<&Value>) -> laravel::Result<Option<BankingConnection>> {
    let Some(state) = state.and_then(Value::as_str).filter(|state| !state.is_empty()) else {
        return Ok(None);
    };

    BankingConnection::query()
        .filter(BankingConnection::state_token.eq(state))
        .first()
        .await
}

/// The provider session for the code, or `None` when the exchange fails, which burns the state
/// token with it.
async fn create_session(
    code: &str,
    connection: Option<&mut BankingConnection>,
) -> laravel::Result<Option<ExchangedSession>> {
    let created = match EnableBankingProvider::configured().await?.create_session(code).await {
        Ok(session) => return Ok(Some(session)),
        Err(error) => error.to_string(),
    };
    tracing::error!(error = created, "EnableBanking session creation failed");

    if let Some(connection) = connection {
        burn_state_token(connection).await;
    }

    Ok(None)
}

/// Points a connection that already has accounts at its new session and resyncs it.
async fn complete_reconnect(user: &User, connection: &mut BankingConnection, session: &Value) -> Finish {
    let unlinked = match reconnect(connection, session).await {
        Reconnect::Done { unlinked } => unlinked,
        Reconnect::WrongLogin => return finish_with_error(user, translate(WRONG_LOGIN_ERROR), Some(connection)),
        Reconnect::Superseded => return finish_as_it_stands(user, connection),
        Reconnect::Failed => return finish_with_error(user, translate(NOT_COMPLETED), Some(connection)),
    };
    let flash = if unlinked == 0 {
        ("success", translate(RECONNECTED))
    } else {
        let count = i64::try_from(unlinked).unwrap_or(i64::MAX);
        // The flash has no warning level, and a success would hide that an account stopped syncing.
        ("error", translations().choice(ACCOUNTS_UNLINKED, count, &[]))
    };

    Finish::to("/settings/connections", Some(flash), connection)
}

/// The bank was asked and shared nothing, so "please try again" would end here every time.
async fn finish_without_accounts(
    user: &User,
    connection: &mut BankingConnection,
    exchanged: &ExchangedSession,
) -> laravel::Result<Finish> {
    let (stage, answer) = match &exchanged.looked_up {
        Some(looked_up) => ("lookup", looked_up),
        None => ("exchange", &exchanged.session),
    };
    let shape = SessionShape::of(answer);
    tracing::warn!(
        context = %connection.log_context(),
        stage,
        session_status = shape.session_status,
        accounts_count = shape.accounts_count,
        accounts_type = shape.accounts_type,
        keys = shape.keys,
        "EnableBanking session has no accounts"
    );

    if !close_without_accounts(connection).await? {
        return Ok(finish_superseded(user, connection, &exchanged.session).await);
    }
    revoke_unclaimed_session(connection, &exchanged.session).await;

    let message = translations().line_with(NO_ACCOUNTS_SHARED, &[("bank", &connection.aspsp_name)]);

    Ok(finish_with_error(user, message, Some(connection)))
}

async fn finish_superseded(user: &User, connection: &BankingConnection, session: &Value) -> Finish {
    revoke_unclaimed_session(connection, session).await;

    finish_as_it_stands(user, connection)
}

fn finish_as_it_stands(user: &User, connection: &BankingConnection) -> Finish {
    if !connection.is_active() || connection.deleted_at.is_some() {
        return finish_with_error(user, translate(NOT_COMPLETED), Some(connection));
    }

    Finish::to(
        "/settings/connections",
        Some(("success", translate(RECONNECTED))),
        connection,
    )
}

fn translations() -> Translations {
    Translations::of(&current_language())
}

/// Parks the session's accounts on the connection for the user to map. Onboarding skips the mapping
/// screen for a single account, which is no choice, and creates it straight away.
async fn complete_first_connection(
    user: &User,
    connection: &mut BankingConnection,
    session: &Value,
) -> laravel::Result<Finish> {
    if !park_accounts(connection, session).await? {
        return Ok(finish_superseded(user, connection, session).await);
    }

    // The new session has just revoked the one any sibling holds, whether or not the user finishes
    // mapping this connection.
    repoint_sibling_connections(connection, session)
        .await
        .map_err(without_text)?;
    if close_when_synced_elsewhere(connection).await? {
        return Ok(finish_with_error(user, translate(SYNCED_ELSEWHERE), None));
    }

    if !user.is_onboarded() {
        if connection.offerable_pending_accounts().await?.len() > 1 {
            return Ok(Finish::to("/onboarding?step=create-account", None, connection));
        }

        if create_accounts_from_pending(user, connection).await? {
            SyncBankingConnectionJob::queue_for(connection, BankingSyncTrigger::Connect).await?;
        }

        return Ok(Finish::to(
            "/onboarding?step=create-account",
            Some(("success", "Bank account connected successfully.".to_owned())),
            connection,
        ));
    }

    Ok(Finish::to(
        &format!("/open-banking/connections/{}/map-accounts", connection.id),
        None,
        connection,
    ))
}

/// Cleans up after an authorization the bank didn't complete. Only the connection the state token
/// names is touched ([`BankingConnection::abandon_authorization`]).
async fn authorization_error(
    query: &Map<String, Value>,
    user: &User,
    connection: Option<&mut BankingConnection>,
) -> laravel::Result<Finish> {
    let code = query.get("error").and_then(Value::as_str);
    let description = query.get("error_description").and_then(Value::as_str);
    let message = authorization_error_message(code, description);

    // The bank is logged because these failures are bank-specific.
    tracing::warn!(
        error = code,
        description,
        aspsp_name = connection.as_ref().map(|connection| connection.aspsp_name.as_str()),
        connection_id = connection.as_ref().map(|connection| connection.id.to_string()),
        "EnableBanking authorization error"
    );

    if let Some(connection) = connection {
        connection.abandon_authorization(message.clone()).await?;

        return Ok(finish_with_error(user, message, Some(connection)));
    }

    Ok(finish_with_error(user, message, None))
}

/// `access_denied` is the only code the user causes, and the only one whose description ("Cancelled
/// by user") is worth showing. The rest are ours or the bank's to fix.
fn authorization_error_message(code: Option<&str>, description: Option<&str>) -> String {
    if code != Some("access_denied") {
        return translate(NOT_COMPLETED);
    }

    match description {
        Some(description) if !description.is_empty() => description.to_owned(),
        _ => translate("Authorization was denied or cancelled."),
    }
}

/// Abandons the callback with a message. A user still onboarding has no connections screen yet: the
/// onboarding hub names the bank to retry with, by the (name, country) pair the provider keys it by.
fn finish_with_error(user: &User, message: String, connection: Option<&BankingConnection>) -> Finish {
    if user.is_onboarded() {
        return Finish {
            path: "/settings/connections".to_owned(),
            flash: Some(("error", message)),
            bank: None,
        };
    }

    let mut path = "/onboarding?step=create-account".to_owned();
    if let Some(connection) = connection
        && is_truthy(&connection.aspsp_name)
        && is_truthy(&connection.aspsp_country)
    {
        path.push_str(&format!(
            "&connect_error={}&connect_country={}",
            rawurlencode(&connection.aspsp_name),
            rawurlencode(&connection.aspsp_country)
        ));
    }

    Finish {
        path,
        flash: Some(("error", message)),
        bank: connection.map(|connection| connection.aspsp_name.clone()),
    }
}

/// Finds the pending connection a callback without a state token belongs to: by the bank, then by
/// an IBAN its accounts hold, then the only one. Never an arbitrary latest one, which could attach
/// one bank's session to another bank's accounts.
async fn pending_connection_for_session(user: &User, session: &Value) -> laravel::Result<Option<BankingConnection>> {
    let pending = user
        .banking_connections()
        .filter(BankingConnection::status.eq(BankingConnectionStatus::Pending))
        .get()
        .await?;
    if pending.is_empty() {
        return Ok(None);
    }

    let name = session["aspsp"]["name"].as_str();
    let country = session["aspsp"]["country"].as_str();
    if let (Some(name), Some(country)) = (name, country)
        && let Some(matched) = pending
            .iter()
            .find(|connection| connection.aspsp_name == name && connection.aspsp_country == country)
    {
        return Ok(Some(matched.clone()));
    }

    let ibans: Vec<String> = session_accounts(session)
        .iter()
        .filter_map(|account| account["account_id"]["iban"].as_str())
        .filter(|iban| is_truthy(iban))
        .map(ToOwned::to_owned)
        .collect();
    if !ibans.is_empty() {
        for connection in &pending {
            if connection
                .accounts()
                .filter(Account::iban.is_in(ibans.iter().map(String::as_str)))
                .exists()
                .await?
            {
                return Ok(Some(connection.clone()));
            }
        }
    }

    if let [only] = pending.as_slice() {
        return Ok(Some(only.clone()));
    }

    tracing::warn!(
        user_id = %user.id,
        pending_connection_ids = ?pending.iter().map(|connection| connection.id).collect::<Vec<_>>(),
        aspsp_name = name,
        aspsp_country = country,
        "Unable to disambiguate pending EnableBanking callback"
    );

    Ok(None)
}

fn session_accounts(session: &Value) -> &[Value] {
    session["accounts"].as_array().map(Vec::as_slice).unwrap_or_default()
}

/// Whether a string is neither empty nor `"0"`.
fn is_truthy(text: &str) -> bool {
    loose_casts::bool(&Value::from(text))
}

impl Finish {
    fn to(path: &str, flash: Option<(&'static str, String)>, connection: &BankingConnection) -> Self {
        Self {
            path: path.to_owned(),
            flash,
            bank: Some(connection.aspsp_name.clone()),
        }
    }

    /// A redirect for a signed-in browser. Without a session (Safari), the destinations are behind
    /// the login: the connection is already finalized, so a standalone page says so instead, naming
    /// the bank, the one thing the user can recognise there.
    fn respond(self, signed_in: bool) -> laravel::Result<Response> {
        if !signed_in {
            let (status, message) = match self.flash {
                Some(("error", message)) => ("error", message),
                Some((_, message)) => ("success", message),
                None => ("success", translate("Your bank account is connected.")),
            };

            return Ok(inertia::render(
                "open-banking/connection-complete",
                props! {
                    status => status,
                    message => message,
                    bank => self.bank,
                },
            )
            .into_response());
        }

        let redirect = Redirect::to(laravel::url::to(&self.path));
        Ok(match self.flash {
            Some((key, message)) => redirect.with(key, message).into_response(),
            None => redirect.into_response(),
        })
    }
}
