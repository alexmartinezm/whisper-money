use laravel::db::{self, DatabaseError};
use laravel::model::update;
use laravel::str::Uuid;
use serde_json::Value;

use crate::actions::open_banking::{repoint_sibling_connections, revoke_session_quietly};
use crate::enums::{BankingConnectionStatus, BankingSyncTrigger};
use crate::jobs::banking::SyncBankingConnectionJob;
use crate::models::concerns::SoftDeletes;
use crate::models::{Account, BankingConnection, ProviderSession, WRONG_LOGIN_ERROR};
use crate::services::banking::session_accounts::{self, KnownAccount};

#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub enum Reconnect {
    Done { unlinked: usize },
    WrongLogin,
    Superseded,
    Failed,
}

/// The bank has already spent the code, so a second callback with this state could only fail: its token
/// is used up even when nothing is saved.
pub async fn reconnect(connection: &mut BankingConnection, session: &Value) -> Reconnect {
    let mut current = connection.clone();
    let mut applied = None;
    let written = db::transaction(async |_| {
        applied = Some(apply(&mut current, session).await?);

        Ok(())
    })
    .await;
    if let Err(error) = &written {
        tracing::error!(
            context = %connection.log_context(),
            failure = failure_kind(error),
            "EnableBanking reconnect failed"
        );
    }

    // A failure after the commit is a sync that couldn't be queued: the scheduled one covers it.
    let applied = applied.filter(|_| {
        written
            .as_ref()
            .map_or_else(|error| error.is::<db::AfterCommitError>(), |()| true)
    });
    let Some(applied) = applied else {
        revoke_unclaimed_session(connection, session).await;
        burn_state_token(connection).await;

        return Reconnect::Failed;
    };
    *connection = current;

    match applied {
        Applied::WrongLogin => {
            tracing::warn!(
                context = %connection.log_context(),
                "EnableBanking reconnect covered none of the connection's accounts"
            );
            revoke_unclaimed_session(connection, session).await;

            Reconnect::WrongLogin
        }
        Applied::Superseded => {
            tracing::info!(
                context = %connection.log_context(),
                "EnableBanking callback finished after a newer one"
            );
            revoke_unclaimed_session(connection, session).await;

            Reconnect::Superseded
        }
        Applied::Moved { unlinked } => {
            for account_id in &unlinked {
                tracing::warn!(
                    context = %connection.log_context(),
                    account_id = %account_id,
                    "Unlinked an EnableBanking account its new session does not return"
                );
            }

            Reconnect::Done {
                unlinked: unlinked.len(),
            }
        }
    }
}

/// Not when another callback has given it a session since: whatever deleted it then stands.
pub async fn restore(connection: &BankingConnection) -> laravel::Result<()> {
    let is_on_the_loaded_session = match &connection.session_id {
        Some(session_id) => BankingConnection::session_id.eq(session_id),
        None => BankingConnection::session_id.is_null(),
    };
    BankingConnection::query()
        .filter(BankingConnection::id.eq(connection.id) & is_on_the_loaded_session)
        .update()
        .deleted_at(None::<laravel::time::Timestamp>)
        .await
        .map_err(without_text)?;

    Ok(())
}

enum Applied {
    Moved { unlinked: Vec<Uuid> },
    WrongLogin,
    Superseded,
}

struct TakenUp {
    newer_token: Option<String>,
}

/// `None` when another callback has given the connection a session since this copy was loaded: that one
/// is newer, and this one may write nothing.
async fn take_up(connection: &mut BankingConnection) -> laravel::Result<Option<TakenUp>> {
    let (loaded_session, answered) = (connection.session_id.clone(), connection.state_token.clone());
    connection.lock_with_siblings().await?;
    connection.refresh_locked().await?;
    if connection.session_id != loaded_session {
        return Ok(None);
    }
    // Cancelled since it was loaded: an accepted code proves the user did authorize.
    if connection.deleted_at.is_some() {
        update!(connection {
            deleted_at: None::<laravel::time::Timestamp>
        })
        .await?;
    }

    Ok(Some(TakenUp {
        newer_token: connection
            .state_token
            .clone()
            .filter(|_| connection.state_token != answered),
    }))
}

async fn apply(connection: &mut BankingConnection, session: &Value) -> laravel::Result<Applied> {
    let Some(TakenUp { newer_token }) = take_up(connection).await? else {
        return Ok(Applied::Superseded);
    };
    let provider_session = ProviderSession::from_answer(session)?;

    let sibling_uids = repoint_sibling_connections(connection, session).await?;
    let accounts = connection
        .accounts()
        .order_by(Account::created_at)
        .order_by(Account::id)
        .get()
        .await?;
    let known: Vec<KnownAccount> = accounts
        .iter()
        .map(|account| KnownAccount {
            iban: account.iban.as_deref(),
            currency: &account.currency_code,
        })
        .collect();
    let session_accounts = session_accounts::listed(session);
    let matches = session_accounts::match_accounts(&known, &session_accounts, &sibling_uids);

    if !session_accounts.is_empty() && matches.iter().all(Option::is_none) {
        update!(connection {
            status: connection.status_after_failed_reconnect(),
            error_message: Some(WRONG_LOGIN_ERROR.to_owned()),
            state_token: newer_token,
        })
        .await?;

        return Ok(Applied::WrongLogin);
    }

    connection.activate_with_session(&provider_session, newer_token).await?;
    let mut unlinked = Vec::new();
    if !session_accounts.is_empty() {
        for (account, matched) in accounts.iter().zip(matches) {
            if matched.is_none() {
                unlinked.push(account.id);
            }
            // An unmatched account loses its uid: that one belongs to the session just replaced, and
            // syncing it would expire the whole connection.
            let (uid, iban) = matched.map_or((None, None), |matched| (Some(matched.uid), matched.iban));
            Account::query()
                .filter(Account::id.eq(account.id))
                .update()
                .external_account_id(uid)
                .iban(iban.or_else(|| account.iban.clone()))
                .await?;
        }
    }

    let connection = connection.clone();
    db::after_commit(async move || {
        SyncBankingConnectionJob::queue_for(&connection, BankingSyncTrigger::Reconnect).await
    })
    .await?;

    Ok(Applied::Moved { unlinked })
}

pub async fn park_accounts(connection: &mut BankingConnection, session: &Value) -> laravel::Result<bool> {
    let provider_session = ProviderSession::from_answer(session)?;

    db::transaction(async |_| {
        let Some(TakenUp { newer_token }) = take_up(connection).await? else {
            return Ok(false);
        };
        update!(connection {
            session_id: Some(provider_session.session_id.clone()),
            status: BankingConnectionStatus::AwaitingMapping,
            valid_until: provider_session.access.valid_until,
            pending_accounts_data: Some(session.get("accounts").cloned().unwrap_or(Value::Null)),
            state_token: newer_token,
        })
        .await?;

        Ok(true)
    })
    .await
    .map_err(without_text)
}

pub async fn close_without_accounts(connection: &mut BankingConnection) -> laravel::Result<bool> {
    db::transaction(async |_| {
        let Some(TakenUp { newer_token }) = take_up(connection).await? else {
            return Ok(false);
        };
        update!(connection {
            deleted_at: Some(laravel::now().timestamp()),
            state_token: newer_token,
        })
        .await?;

        Ok(true)
    })
    .await
    .map_err(without_text)
}

/// Nothing here could revoke the session later. A sibling may have taken it, and then it stays.
pub async fn revoke_unclaimed_session(connection: &BankingConnection, session: &Value) {
    let Some(session_id) = session["session_id"].as_str().filter(|id| !id.is_empty()) else {
        return;
    };
    let held = BankingConnection::query()
        .filter(BankingConnection::session_id.eq(session_id) & BankingConnection::not_deleted())
        .exists()
        .await;

    match held {
        Ok(true) => {}
        Ok(false) => revoke_session_quietly(connection, session_id).await,
        Err(error) => tracing::warn!(
            context = %connection.log_context(),
            failure = failure_kind(&error),
            "Could not tell whether an EnableBanking session is in use"
        ),
    }
}

/// Leaves a token the user has got since by starting again, which a write on this stale copy would not.
pub async fn burn_state_token(connection: &mut BankingConnection) {
    let Some(answered) = connection.state_token.take() else {
        return;
    };
    let burnt = BankingConnection::query()
        .filter(BankingConnection::id.eq(connection.id) & BankingConnection::state_token.eq(&answered))
        .update()
        .state_token(None::<String>)
        .await;
    if let Err(error) = burnt {
        tracing::error!(
            context = %connection.log_context(),
            failure = failure_kind(&error),
            "Could not use up an EnableBanking state token"
        );
    }
}

/// The session is not revoked: the sibling is using it.
pub async fn close_when_synced_elsewhere(connection: &mut BankingConnection) -> laravel::Result<bool> {
    db::transaction(async |_| {
        connection.lock_with_siblings().await?;
        connection.refresh_locked().await?;
        if connection.status != BankingConnectionStatus::AwaitingMapping
            || connection.mappable_pending_accounts().is_empty()
            || !connection.offerable_pending_accounts().await?.is_empty()
            || connection.accounts().exists().await?
        {
            return Ok(false);
        }
        update!(connection {
            deleted_at: Some(laravel::now().timestamp())
        })
        .await?;

        Ok(true)
    })
    .await
    .map_err(without_text)
}

/// For a failure that leaves the callback, where the framework logs its text and reports it.
pub fn without_text(error: laravel::Error) -> laravel::Error {
    laravel::Error::msg(failure_kind(&error))
}

/// Logged instead of the failure's text, which may quote the session id, a credential.
fn failure_kind(error: &laravel::Error) -> String {
    let database = error.chain().find_map(|cause| cause.downcast_ref::<DatabaseError>());
    if let Some(database) = database {
        return database.as_server_error().map_or_else(
            || "database".to_owned(),
            |server| format!("database: {:?}", server.kind),
        );
    }

    if error.is::<db::AfterCommitError>() {
        "the sync could not be queued".to_owned()
    } else {
        "unexpected".to_owned()
    }
}
