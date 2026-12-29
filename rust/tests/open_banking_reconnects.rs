use crate::support;
use crate::support::logs::Logs;
use app::actions::bank_sessions::{Reconnect, close_without_accounts, park_accounts, reconnect};
use app::enums::{BankingConnectionActionReason, BankingConnectionStatus, BankingProvider, BankingSyncTrigger};
use app::jobs::banking::SyncBankingConnectionJob;
use app::mail::banking::BankingConnectionActionRequiredEmail;
use app::models::{Account, BankingConnection, User};
use app::services::banking::enable_banking::EnableBankingProvider;
use laravel::http::client as http;
use laravel::model::{create, update};
use laravel::testing::TestResponse;
use laravel::testing::prelude::*;
use laravel::time::ToSpan;
use laravel::{mail, queue};
use serde_json::{Value, json};
use tracing::Level;

const WRONG_LOGIN: &str = "This bank login does not cover the accounts on this connection, so the connection was left as it was. Try again with the login you used for them.";
const NOT_COMPLETED: &str = "We could not complete the connection with your bank. Please try again later.";
const SYNCED_ELSEWHERE: &str = "These accounts already sync through your existing connection to this bank.";
const CONNECTIONS: &str = "http://localhost/settings/connections";
const NEW_SESSION: &str = "session-secret-new";
const IBAN_1: &str = "ES0000000000000000000001";
const IBAN_2: &str = "ES0000000000000000000002";
const IBAN_3: &str = "ES0000000000000000000003";

fn app_with_enable_banking() -> Application {
    support::with_enable_banking(app::testing::configure()).create()
}

type Uid<'a> = &'a str;
type Iban<'a> = Option<&'a str>;
type Currency<'a> = &'a str;
type Listed<'a> = (Uid<'a>, Iban<'a>, Currency<'a>);

fn session_of(accounts: &[Listed]) -> http::HttpFake {
    let accounts: Vec<Value> = accounts
        .iter()
        .map(|(uid, iban, currency)| json!({ "uid": uid, "currency": currency, "account_id": { "iban": iban } }))
        .collect();

    exchange(json!(accounts)).with("api.enablebanking.com/sessions/*", json!({}))
}

fn exchange(accounts: Value) -> http::HttpFake {
    http::fake().with(
        "api.enablebanking.com/sessions",
        json!({
            "session_id": NEW_SESSION,
            "status": "AUTHORIZED",
            "aspsp": { "name": "Joint Bank", "country": "ES" },
            "access": { "valid_until": "2099-03-18T10:00:00Z" },
            "accounts": accounts,
        }),
    )
}

fn revokes(provider: &http::HttpFake) -> usize {
    provider
        .sent()
        .iter()
        .filter(|request| request.method() == "DELETE")
        .inspect(|request| assert!(request.url().ends_with(&format!("/sessions/{NEW_SESSION}"))))
        .count()
}

async fn fresh(connection: &BankingConnection) -> laravel::Result<BankingConnection> {
    Ok(BankingConnection::query()
        .filter(BankingConnection::id.eq(connection.id))
        .first()
        .await?
        .expect("the connection"))
}

async fn reread(account: &Account) -> laravel::Result<Account> {
    Ok(Account::find(account.id).await?.expect("the account"))
}

async fn uid(account: &Account) -> laravel::Result<Option<String>> {
    Ok(reread(account).await?.external_account_id)
}

async fn connection_of(user: &User, session: &str) -> laravel::Result<BankingConnection> {
    create!(BankingConnection::factory() {
        user_id: user.id,
        aspsp_name: "Joint Bank",
        aspsp_country: "ES",
        session_id: Some(session.to_owned()),
        valid_until: Some(laravel::now().timestamp() + 24.hours()),
    })
    .await
}

async fn reconnecting(user: &User) -> laravel::Result<BankingConnection> {
    let mut connection = connection_of(user, "old-session").await?;
    update!(connection {
        status: BankingConnectionStatus::Pending,
        state_token: Some("state-1".to_owned()),
    })
    .await?;

    Ok(connection)
}

async fn account_in(
    connection: &BankingConnection,
    old_uid: &str,
    iban: Option<&str>,
    currency: &str,
) -> laravel::Result<Account> {
    let earlier = connection.accounts().count().await?;
    create!(Account::factory() {
        user_id: connection.user_id,
        banking_connection_id: Some(connection.id),
        external_account_id: Some(old_uid.to_owned()),
        iban: iban.map(ToOwned::to_owned),
        currency_code: currency,
        created_at: Some(laravel::now().timestamp() - 24.hours() + i64::try_from(earlier)?.minutes()),
    })
    .await
}

async fn account(connection: &BankingConnection, old_uid: &str, iban: Option<&str>) -> laravel::Result<Account> {
    account_in(connection, old_uid, iban, "EUR").await
}

async fn come_back(app: &Application, user: &User) -> TestResponse {
    app.get("/open-banking/callback?code=code-1&state=state-1")
        .acting_as(user)
        .await
}

fn assert_never_logged(logs: &Logs, secret: &str) {
    for level in [Level::ERROR, Level::WARN, Level::INFO] {
        let logged = format!("{:?}", logs.at(level));
        assert!(!logged.contains(secret), "{logged}");
    }
}

#[laravel::test(app = app_with_enable_banking)]
async fn a_reconnect_unlinks_what_the_session_leaves_out_and_says_how_many(app: Application) -> laravel::Result<()> {
    for (lost, locale, expected) in [
        (
            1,
            "en",
            "Reconnected, but 1 account no longer syncs. Review it in Synced accounts.",
        ),
        (
            2,
            "en",
            "Reconnected, but 2 accounts no longer sync. Review them in Synced accounts.",
        ),
        (
            2,
            "es",
            "Reconectada, pero 2 cuentas ya no se sincronizan. Revísalas en Cuentas sincronizadas.",
        ),
    ] {
        BankingConnection::query().update().state_token(None::<String>).await?;
        let queue = queue::fake();
        let provider = session_of(&[("new-3", Some(IBAN_3), "EUR"), ("new-1", Some(IBAN_1), "EUR")]);
        let user = create!(User::factory().onboarded() { locale: Some(locale.to_owned()) }).await?;
        let connection = reconnecting(&user).await?;
        let kept = account(&connection, "old-1", Some(IBAN_1)).await?;
        let mut dropped = Vec::new();
        for index in 0..lost {
            dropped.push(account(&connection, "old-2", Some(&format!("ES000000000000000000009{index}"))).await?);
        }
        let logs = Logs::capture();

        come_back(&app, &user)
            .await
            .assert_redirect_to(CONNECTIONS)
            .assert_session_missing("success")
            .assert_session_has("error", expected);

        assert_eq!(uid(&kept).await?.as_deref(), Some("new-1"));
        let unlinked: Vec<_> = logs
            .at(Level::WARN)
            .iter()
            .filter(|line| {
                line.field("message") == Some("Unlinked an EnableBanking account its new session does not return")
            })
            .filter_map(|line| line.field("account_id").map(ToOwned::to_owned))
            .collect();
        for account in &dropped {
            assert_eq!(uid(account).await?, None);
            assert_eq!(reread(account).await?.iban, account.iban);
            assert!(unlinked.contains(&account.id.to_string()), "{unlinked:?}");
        }
        assert_eq!(unlinked.len(), lost);
        assert_never_logged(&logs, NEW_SESSION);
        let connection = fresh(&connection).await?;
        assert_eq!(connection.status, BankingConnectionStatus::Active);
        assert_eq!(connection.session_id.as_deref(), Some(NEW_SESSION));
        assert_eq!(revokes(&provider), 0);
        queue.assert_pushed_times::<SyncBankingConnectionJob>(1);
    }

    Ok(())
}

async fn with_another_login(user: &User, hours_left: i64) -> laravel::Result<(BankingConnection, Account, Account)> {
    let mut connection = reconnecting(user).await?;
    update!(connection {
        valid_until: Some(laravel::now().timestamp() + hours_left.hours()),
    })
    .await?;
    let first = account(&connection, "old-1", Some(IBAN_1)).await?;
    let second = account(&connection, "old-2", None).await?;

    Ok((connection, first, second))
}

#[laravel::test(app = app_with_enable_banking)]
async fn the_wrong_login_leaves_the_connection_on_its_old_session(app: Application) -> laravel::Result<()> {
    let queue = queue::fake();
    for (hours_left, status) in [
        (24, BankingConnectionStatus::Error),
        (-24, BankingConnectionStatus::Expired),
    ] {
        BankingConnection::query().update().state_token(None::<String>).await?;
        let provider = session_of(&[("new-3", Some(IBAN_3), "EUR")]);
        let user = User::factory().onboarded().create().await?;
        let (connection, first, second) = with_another_login(&user, hours_left).await?;
        Account::query()
            .filter(Account::iban.is_null())
            .update()
            .iban(Some(IBAN_2.to_owned()))
            .await?;
        let sibling = connection_of(&user, "sibling-session").await?;
        let siblings = account(&sibling, "sibling-old", Some("ES0000000000000000000009")).await?;
        let before = fresh(&connection).await?;
        let logs = Logs::capture();

        come_back(&app, &user)
            .await
            .assert_redirect_to(CONNECTIONS)
            .assert_session_has("error", WRONG_LOGIN);

        let after = fresh(&connection).await?;
        assert_eq!(after.status, status);
        assert_eq!(after.session_id.as_deref(), Some("old-session"));
        assert_eq!(after.valid_until, before.valid_until);
        assert_eq!(after.error_message.as_deref(), Some(WRONG_LOGIN));
        assert_eq!(after.state_token, None);
        assert_eq!(uid(&first).await?.as_deref(), Some("old-1"));
        assert_eq!(uid(&second).await?.as_deref(), Some("old-2"));
        assert_eq!(uid(&siblings).await?.as_deref(), Some("sibling-old"));
        assert_eq!(fresh(&sibling).await?.session_id.as_deref(), Some("sibling-session"));
        assert_eq!(revokes(&provider), 1);
        assert_never_logged(&logs, NEW_SESSION);
    }
    queue.assert_nothing_pushed();

    Ok(())
}

#[laravel::test(app = app_with_enable_banking)]
async fn the_wrong_login_keeps_why_the_connection_needed_its_owner(app: Application) -> laravel::Result<()> {
    let mails = mail::fake();
    for (reason, hours_left) in [
        (BankingConnectionActionReason::ConsentExpired, 24),
        (BankingConnectionActionReason::AuthFailed, 24),
        (BankingConnectionActionReason::SyncKeepsFailing, 24),
        (BankingConnectionActionReason::BankKeepsRejecting, -24),
    ] {
        BankingConnection::query().update().state_token(None::<String>).await?;
        let _provider = session_of(&[("new-3", Some(IBAN_3), "EUR")]);
        let user = User::factory().onboarded().create().await?;
        let mut connection = reconnecting(&user).await?;
        update!(connection {
            action_required_reason: Some(reason),
            valid_until: Some(laravel::now().timestamp() + hours_left.hours()),
        })
        .await?;
        account(&connection, "old-1", Some(IBAN_1)).await?;

        come_back(&app, &user).await.assert_session_has("error", WRONG_LOGIN);

        let after = fresh(&connection).await?;
        assert_eq!(after.status, reason.status(), "{reason:?}");
        assert_eq!(after.action_required_reason, Some(reason));
    }
    assert!(mails.queued::<BankingConnectionActionRequiredEmail>().is_empty());

    Ok(())
}

#[laravel::test(app = app_with_enable_banking)]
async fn an_early_renewal_with_the_wrong_login_needs_another_try(app: Application) -> laravel::Result<()> {
    let _provider = session_of(&[("new-3", Some(IBAN_3), "EUR")]);
    let user = create!(User::factory().onboarded() { locale: Some("es".to_owned()) }).await?;
    let mut connection = reconnecting(&user).await?;
    update!(connection {
        status: BankingConnectionStatus::Active
    })
    .await?;
    account(&connection, "old-1", Some(IBAN_1)).await?;

    come_back(&app, &user).await.assert_session_has(
        "error",
        "Este usuario del banco no incluye las cuentas de esta conexión, así que la conexión se ha quedado como estaba. Inténtalo de nuevo con el usuario que usaste para ellas.",
    );

    let after = fresh(&connection).await?;
    assert_eq!(after.status, BankingConnectionStatus::Error);
    // Kept in English: the connections page recognises it whatever language it was written in.
    assert_eq!(after.error_message.as_deref(), Some(WRONG_LOGIN));
    let page = app.get("/settings/connections").acting_as(&user).await.assert_inertia();
    let shown = page.prop("connections").cloned().unwrap_or_default();
    assert_eq!(shown[0]["failed_on_wrong_login"], true);

    Ok(())
}

#[laravel::test(app = app_with_enable_banking)]
async fn a_sibling_keeps_the_session_that_covers_only_it(app: Application) -> laravel::Result<()> {
    let queue = queue::fake();
    let provider = session_of(&[("new-2", Some(IBAN_2), "EUR"), ("new-3", Some(IBAN_3), "EUR")]);
    let user = User::factory().onboarded().create().await?;
    let connection = reconnecting(&user).await?;
    let mine = account(&connection, "old-1", Some(IBAN_1)).await?;
    let sibling = connection_of(&user, "revoked-session").await?;
    let siblings = account(&sibling, "old-2", Some(IBAN_2)).await?;

    come_back(&app, &user).await.assert_session_has("error", WRONG_LOGIN);

    assert_eq!(uid(&mine).await?.as_deref(), Some("old-1"));
    assert_eq!(fresh(&connection).await?.session_id.as_deref(), Some("old-session"));
    assert_eq!(uid(&siblings).await?.as_deref(), Some("new-2"));
    assert_eq!(fresh(&sibling).await?.session_id.as_deref(), Some(NEW_SESSION));
    assert_eq!(revokes(&provider), 0);
    queue.assert_pushed_times::<SyncBankingConnectionJob>(1);
    queue.assert_pushed_where::<SyncBankingConnectionJob>(|job| {
        job.banking_connection.id == sibling.id && job.trigger == BankingSyncTrigger::Reconnect
    });

    Ok(())
}

#[laravel::test(app = app_with_enable_banking)]
async fn a_failing_revoke_changes_nothing_about_the_wrong_login(app: Application) -> laravel::Result<()> {
    let _provider = exchange(json!([{ "uid": "new-3", "account_id": { "iban": IBAN_3 } }])).with(
        "api.enablebanking.com/sessions/*",
        http::response()
            .status(404)
            .json(json!({ "message": format!("No session {NEW_SESSION}") })),
    );
    let user = User::factory().onboarded().create().await?;
    let connection = reconnecting(&user).await?;
    account(&connection, "old-1", Some(IBAN_1)).await?;
    let logs = Logs::capture();

    come_back(&app, &user)
        .await
        .assert_redirect_to(CONNECTIONS)
        .assert_session_has("error", WRONG_LOGIN);

    assert_eq!(fresh(&connection).await?.status, BankingConnectionStatus::Error);
    assert_never_logged(&logs, NEW_SESSION);

    Ok(())
}

#[laravel::test(app = app_with_enable_banking)]
async fn a_reconnect_that_fails_halfway_leaves_everything_as_it_was(app: Application) -> laravel::Result<()> {
    let queue = queue::fake();
    let provider = session_of(&[
        ("new-1", Some(IBAN_1), "EUR"),
        ("new-2", Some(IBAN_2), "EUR"),
        ("new-3", Some(IBAN_3), "EUR"),
    ]);
    let user = User::factory().onboarded().create().await?;
    let connection = reconnecting(&user).await?;
    let first = account(&connection, "old-1", Some(IBAN_1)).await?;
    let second = account(&connection, "old-3", Some(IBAN_3)).await?;
    let sibling = connection_of(&user, "sibling-session").await?;
    let siblings = account(&sibling, "old-2", Some(IBAN_2)).await?;
    let updates = std::sync::atomic::AtomicUsize::new(0);
    support::fail_queries(move |sql| {
        sql.starts_with("update `accounts`") && updates.fetch_add(1, std::sync::atomic::Ordering::Relaxed) == 2
    });
    let logs = Logs::capture();

    come_back(&app, &user)
        .await
        .assert_redirect_to(CONNECTIONS)
        .assert_session_has("error", NOT_COMPLETED);

    let after = fresh(&connection).await?;
    assert_eq!(after.status, BankingConnectionStatus::Pending);
    assert_eq!(after.session_id.as_deref(), Some("old-session"));
    assert_eq!(after.state_token, None);
    assert_eq!(uid(&first).await?.as_deref(), Some("old-1"));
    assert_eq!(uid(&second).await?.as_deref(), Some("old-3"));
    assert_eq!(uid(&siblings).await?.as_deref(), Some("old-2"));
    assert_eq!(fresh(&sibling).await?.session_id.as_deref(), Some("sibling-session"));
    assert_eq!(revokes(&provider), 1);
    queue.assert_nothing_pushed();
    assert_eq!(logs.reported().len(), 1, "{:?}", logs.reported());
    assert_never_logged(&logs, NEW_SESSION);
    assert_never_logged(&logs, "the database gave up");

    // The rollback left no lock behind that would hold the next sync back.
    SyncBankingConnectionJob::queue_for(&sibling, BankingSyncTrigger::Manual).await?;
    queue.assert_pushed_times::<SyncBankingConnectionJob>(1);

    Ok(())
}

async fn uids_after_reconnecting(
    app: &Application,
    accounts: &[(Iban<'_>, Currency<'_>)],
    session: &[Listed<'_>],
) -> laravel::Result<Vec<Option<String>>> {
    BankingConnection::query().update().state_token(None::<String>).await?;
    let _queue = queue::fake();
    let _provider = session_of(session);
    let user = User::factory().onboarded().create().await?;
    let connection = reconnecting(&user).await?;
    let mut created = Vec::new();
    for (index, (iban, currency)) in accounts.iter().enumerate() {
        created.push(account_in(&connection, &format!("old-{index}"), *iban, currency).await?);
    }

    come_back(app, &user).await.assert_redirect_to(CONNECTIONS);

    let mut uids = Vec::new();
    for account in &created {
        uids.push(uid(account).await?);
    }

    Ok(uids)
}

fn uids(expected: &[Option<&str>]) -> Vec<Option<String>> {
    expected.iter().map(|uid| uid.map(ToOwned::to_owned)).collect()
}

#[laravel::test(app = app_with_enable_banking)]
async fn an_older_reconnect_leaves_a_newer_one_its_state_token(app: Application) -> laravel::Result<()> {
    let _queue = queue::fake();
    let _provider = session_of(&[("new-1", Some(IBAN_1), "EUR")]).with(
        "api.enablebanking.com/auth",
        json!({ "url": "https://bank.example.com/authorize", "authorization_id": "auth-2" }),
    );
    for fails in [false, true] {
        let user = User::factory().onboarded().create().await?;
        let connection = reconnecting(&user).await?;
        account(&connection, "old-1", Some(IBAN_1)).await?;
        let mut loaded_by_the_older = fresh(&connection).await?;
        app.post(format!("/open-banking/connections/{}/reauthorize", connection.id))
            .acting_as(&user)
            .await
            .assert_ok();
        let newer = fresh(&connection).await?.state_token;
        assert_ne!(newer, loaded_by_the_older.state_token);

        let session = json!({
            "session_id": if fails { Value::Null } else { json!("session-older") },
            "accounts": [{ "uid": "older-1", "account_id": { "iban": IBAN_1 } }],
        });
        let outcome = reconnect(&mut loaded_by_the_older, &session).await;

        assert_eq!(
            outcome,
            if fails {
                Reconnect::Failed
            } else {
                Reconnect::Done { unlinked: 0 }
            }
        );
        let between = fresh(&connection).await?;
        assert_eq!(between.state_token, newer);
        assert_eq!(
            between.session_id.as_deref(),
            Some(if fails { "old-session" } else { "session-older" })
        );
        app.get(format!(
            "/open-banking/callback?code=code-2&state={}",
            newer.unwrap_or_default()
        ))
        .acting_as(&user)
        .await
        .assert_session_has("success", "Bank account reconnected successfully.");
        let after = fresh(&connection).await?;
        assert_eq!(after.session_id.as_deref(), Some(NEW_SESSION));
        assert_eq!(after.state_token, None);
    }

    Ok(())
}

async fn rows_of(user: &User) -> laravel::Result<Value> {
    let connections = user.banking_connections().order_by(BankingConnection::id).get().await?;
    let sessions: Vec<_> = connections
        .iter()
        .map(|connection| (connection.session_id.clone(), connection.state_token.clone()))
        .collect();
    let accounts = Account::query()
        .filter(Account::user_id.eq(user.id))
        .order_by(Account::id)
        .get()
        .await?;
    let accounts: Vec<_> = accounts
        .iter()
        .map(|account| (account.external_account_id.clone(), account.iban.clone()))
        .collect();

    Ok(json!([connections, sessions, accounts]))
}

#[laravel::test(app = app_with_enable_banking)]
async fn an_older_reconnect_changes_nothing_once_a_newer_one_completed(app: Application) -> laravel::Result<()> {
    for (older, status) in [
        (
            json!([{ "uid": "older-1", "account_id": { "iban": IBAN_1 } }, { "uid": "older-2", "account_id": { "iban": IBAN_2 } }]),
            BankingConnectionStatus::Active,
        ),
        (
            json!([{ "uid": "older-3", "account_id": { "iban": IBAN_3 } }]),
            BankingConnectionStatus::Error,
        ),
    ] {
        BankingConnection::query().update().state_token(None::<String>).await?;
        let queue = queue::fake();
        let provider = exchange(json!([
            { "uid": "new-1", "account_id": { "iban": IBAN_1 } },
            { "uid": "new-2", "account_id": { "iban": IBAN_2 } },
        ]))
        .with("api.enablebanking.com/sessions/*", json!({}))
        .with(
            "api.enablebanking.com/auth",
            json!({ "url": "https://bank.example.com/authorize", "authorization_id": "auth-2" }),
        );
        let user = User::factory().onboarded().create().await?;
        let connection = reconnecting(&user).await?;
        account(&connection, "old-1", Some(IBAN_1)).await?;
        let sibling = connection_of(&user, "sibling-session").await?;
        account(&sibling, "old-2", Some(IBAN_2)).await?;
        let mut loaded_by_the_older = fresh(&connection).await?;
        app.post(format!("/open-banking/connections/{}/reauthorize", connection.id))
            .acting_as(&user)
            .await
            .assert_ok();
        let newer = fresh(&connection).await?.state_token.unwrap_or_default();
        app.get(format!("/open-banking/callback?code=code-2&state={newer}"))
            .acting_as(&user)
            .await
            .assert_session_has("success", "Bank account reconnected successfully.");
        let mut completed = fresh(&connection).await?;
        update!(completed { status: status }).await?;
        let before = rows_of(&user).await?;
        let queued = queue.pushed::<SyncBankingConnectionJob>().len();

        let session = json!({ "session_id": "session-older", "accounts": older });
        let outcome = reconnect(&mut loaded_by_the_older, &session).await;

        assert_eq!(outcome, Reconnect::Superseded);
        assert_eq!(loaded_by_the_older.status, status);
        assert_eq!(rows_of(&user).await?, before);
        assert_eq!(queue.pushed::<SyncBankingConnectionJob>().len(), queued);
        let revoked: Vec<_> = provider
            .sent()
            .iter()
            .filter(|request| request.method() == "DELETE")
            .map(|request| request.url().to_string())
            .collect();
        assert_eq!(revoked, ["https://api.enablebanking.com/sessions/session-older"]);
    }

    Ok(())
}

#[laravel::test(app = app_with_enable_banking)]
async fn an_older_wrong_login_leaves_a_newer_attempt_its_state_token(_app: Application) -> laravel::Result<()> {
    let _provider = http::fake();
    for newer in [Some("state-2".to_owned()), None] {
        let user = User::factory().onboarded().create().await?;
        let connection = reconnecting(&user).await?;
        let linked = account(&connection, "old-1", Some(IBAN_1)).await?;
        let mut loaded = fresh(&connection).await?;
        BankingConnection::query()
            .filter(BankingConnection::id.eq(connection.id))
            .update()
            .state_token(newer.clone())
            .await?;

        let session = json!({
            "session_id": NEW_SESSION,
            "accounts": [{ "uid": "new-3", "account_id": { "iban": IBAN_3 } }],
        });
        assert_eq!(reconnect(&mut loaded, &session).await, Reconnect::WrongLogin);

        let after = fresh(&connection).await?;
        assert_eq!(after.state_token, newer);
        assert_eq!(after.status, BankingConnectionStatus::Error);
        assert!(after.failed_on_wrong_login());
        assert_eq!(after.session_id.as_deref(), Some("old-session"));
        assert_eq!(uid(&linked).await?.as_deref(), Some("old-1"));
        BankingConnection::query().update().state_token(None::<String>).await?;
    }

    Ok(())
}

#[laravel::test(app = app_with_enable_banking)]
async fn a_code_that_completes_after_a_cancellation_is_applied(_app: Application) -> laravel::Result<()> {
    let _queue = queue::fake();
    for deleted in [false, true] {
        let user = User::factory().onboarded().create().await?;
        let connection = reconnecting(&user).await?;
        let linked = account(&connection, "old-1", Some(IBAN_1)).await?;
        let mut loaded = fresh(&connection).await?;
        BankingConnection::query()
            .filter(BankingConnection::id.eq(connection.id))
            .update()
            .state_token(None::<String>)
            .status(BankingConnectionStatus::Error)
            .deleted_at(deleted.then(|| laravel::now().timestamp()))
            .await?;

        let session = json!({
            "session_id": NEW_SESSION,
            "accounts": [{ "uid": "new-1", "account_id": { "iban": IBAN_1 } }],
        });
        assert_eq!(reconnect(&mut loaded, &session).await, Reconnect::Done { unlinked: 0 });

        let after = fresh(&connection).await?;
        assert_eq!(after.status, BankingConnectionStatus::Active);
        assert!(after.deleted_at.is_none());
        assert_eq!(uid(&linked).await?.as_deref(), Some("new-1"));
    }

    Ok(())
}

#[laravel::test(app = app_with_enable_banking)]
async fn an_older_first_connection_changes_nothing_once_a_newer_one_completed(
    _app: Application,
) -> laravel::Result<()> {
    let user = User::factory().onboarded().create().await?;
    let connection = connecting(&user).await?;
    let mut parks = fresh(&connection).await?;
    let mut closes = fresh(&connection).await?;
    let mut completed = fresh(&connection).await?;
    update!(completed {
        session_id: Some("session-newer".to_owned()),
        status: BankingConnectionStatus::Active,
        state_token: None::<String>,
    })
    .await?;
    let before = rows_of(&user).await?;

    let session = json!({ "session_id": "session-older", "accounts": [{ "uid": "older-1" }] });
    assert!(!park_accounts(&mut parks, &session).await?);
    assert!(!close_without_accounts(&mut closes).await?);

    assert_eq!(rows_of(&user).await?, before);

    Ok(())
}

#[laravel::test(app = app_with_enable_banking)]
async fn accounts_find_their_own_in_the_new_session(app: Application) -> laravel::Result<()> {
    let one = Some(IBAN_1);
    let two = Some(IBAN_2);
    type Case<'a> = (
        &'a str,
        Vec<(Option<&'a str>, &'a str)>,
        Vec<Listed<'a>>,
        Vec<Option<&'a str>>,
    );
    let cases: Vec<Case> = vec![
        (
            "the same iban in other spaces and case",
            vec![(Some("es00 0000 0000 0000 0000 0001"), "EUR")],
            vec![("other", two, "EUR"), ("own", one, "EUR")],
            vec![Some("own")],
        ),
        (
            "one iban once per currency",
            vec![(one, "EUR"), (one, "USD")],
            vec![("usd", one, "USD"), ("eur", one, "EUR")],
            vec![Some("eur"), Some("usd")],
        ),
        (
            "a currency the bank doesn't report",
            vec![(one, "EUR")],
            vec![("own", one, "XXX")],
            vec![Some("own")],
        ),
        (
            "a lone iban whose currency changed",
            vec![(one, "EUR")],
            vec![("own", one, "USD")],
            vec![Some("own")],
        ),
        (
            "no ibans: by position, whether or not the account has one",
            vec![(one, "EUR"), (None, "EUR")],
            vec![("first", None, "EUR"), ("second", None, "EUR")],
            vec![Some("first"), Some("second")],
        ),
        (
            "no ibans: never across currencies",
            vec![(one, "EUR")],
            vec![("usd", None, "USD"), ("eur", None, "EUR")],
            vec![Some("eur")],
        ),
        (
            "no ibans and only another currency",
            vec![(one, "EUR")],
            vec![("usd", None, "USD")],
            vec![Some("old-0")],
        ),
        (
            "a card prefers a session account without an iban",
            vec![(None, "EUR")],
            vec![("iban", one, "EUR"), ("card", None, "EUR")],
            vec![Some("card")],
        ),
        (
            "an account without an iban takes any left",
            vec![(None, "EUR")],
            vec![("iban", one, "EUR")],
            vec![Some("iban")],
        ),
        (
            "a closed account and a card don't trade places",
            vec![(one, "EUR"), (None, "EUR")],
            vec![("other", two, "EUR"), ("card", None, "EUR")],
            vec![None, Some("card")],
        ),
        (
            "a stored iban takes no card",
            vec![(one, "EUR")],
            vec![("other", two, "EUR"), ("card", None, "EUR")],
            vec![Some("old-0")],
        ),
        (
            "a session account without a uid",
            vec![(one, "EUR")],
            vec![("", one, "EUR")],
            vec![Some("old-0")],
        ),
        (
            "a session account whose uid is blank",
            vec![(one, "EUR")],
            vec![("   ", one, "EUR")],
            vec![Some("old-0")],
        ),
    ];

    for (case, accounts, session, expected) in cases {
        assert_eq!(
            uids_after_reconnecting(&app, &accounts, &session).await?,
            uids(&expected),
            "{case}"
        );
    }

    Ok(())
}

#[laravel::test(app = app_with_enable_banking)]
async fn an_account_keeps_its_iban_when_the_session_has_none_and_learns_it_when_it_has(
    app: Application,
) -> laravel::Result<()> {
    let _queue = queue::fake();
    for (stored, listed) in [(Some(IBAN_1), None), (None, Some(IBAN_1))] {
        BankingConnection::query().update().state_token(None::<String>).await?;
        let _provider = session_of(&[("new", listed, "EUR")]);
        let user = User::factory().onboarded().create().await?;
        let connection = reconnecting(&user).await?;
        let account = account(&connection, "old", stored).await?;

        come_back(&app, &user)
            .await
            .assert_session_has("success", "Bank account reconnected successfully.");

        let account = reread(&account).await?;
        assert_eq!(account.external_account_id.as_deref(), Some("new"));
        assert_eq!(account.iban.as_deref(), Some(IBAN_1));
    }

    Ok(())
}

#[laravel::test(app = app_with_enable_banking)]
async fn an_account_without_an_iban_never_takes_a_siblings_uid(app: Application) -> laravel::Result<()> {
    let _queue = queue::fake();
    let _provider = session_of(&[("sibling", Some(IBAN_2), "EUR"), ("own", Some(IBAN_1), "EUR")]);
    let user = User::factory().onboarded().create().await?;
    let connection = reconnecting(&user).await?;
    let legacy = account(&connection, "old", None).await?;
    let sibling = connection_of(&user, "revoked-session").await?;
    let siblings = account(&sibling, "sibling-old", Some(IBAN_2)).await?;

    come_back(&app, &user).await.assert_redirect_to(CONNECTIONS);

    assert_eq!(uid(&siblings).await?.as_deref(), Some("sibling"));
    assert_eq!(uid(&legacy).await?.as_deref(), Some("own"));

    Ok(())
}

#[laravel::test(app = app_with_enable_banking)]
async fn cancelling_a_reconnect_with_a_lapsed_consent_leaves_it_expired(app: Application) -> laravel::Result<()> {
    for (hours_left, status) in [
        (-24, BankingConnectionStatus::Expired),
        (24, BankingConnectionStatus::Error),
    ] {
        BankingConnection::query().update().state_token(None::<String>).await?;
        let user = User::factory().onboarded().create().await?;
        let (connection, ..) = with_another_login(&user, hours_left).await?;

        app.get("/open-banking/callback?error=access_denied&error_description=Cancelled&state=state-1")
            .acting_as(&user)
            .await
            .assert_session_has("error", "Cancelled");

        let connection = fresh(&connection).await?;
        assert_eq!(connection.status, status);
        assert_eq!(connection.error_message.as_deref(), Some("Cancelled"));
    }

    Ok(())
}

async fn connecting(user: &User) -> laravel::Result<BankingConnection> {
    create!(BankingConnection::factory().pending() {
        user_id: user.id,
        aspsp_name: "Joint Bank",
        aspsp_country: "ES",
        state_token: Some("state-1".to_owned()),
    })
    .await
}

#[laravel::test(app = app_with_enable_banking)]
async fn accounts_the_exchange_leaves_out_are_looked_up_in_the_session(app: Application) -> laravel::Result<()> {
    let _provider = exchange(json!([]))
        .with(
            "api.enablebanking.com/sessions/*",
            json!({ "status": "AUTHORIZED", "accounts": ["uid-1", { "uid": "uid-2" }, { "uid": null }, ""] }),
        )
        .with(
            "api.enablebanking.com/accounts/uid-1/details",
            json!({ "uid": "uid-1", "currency": "EUR", "account_id": { "iban": IBAN_1 } }),
        )
        .with(
            "api.enablebanking.com/accounts/uid-2/details",
            json!({ "currency": "EUR", "account_id": { "iban": IBAN_2 } }),
        );
    let user = User::factory().onboarded().create().await?;
    let connection = connecting(&user).await?;

    come_back(&app, &user).await.assert_redirect_to(format!(
        "http://localhost/open-banking/connections/{}/map-accounts",
        connection.id
    ));

    let connection = fresh(&connection).await?;
    assert_eq!(connection.status, BankingConnectionStatus::AwaitingMapping);
    assert_eq!(connection.session_id.as_deref(), Some(NEW_SESSION));
    let parked: Vec<_> = connection
        .mappable_pending_accounts()
        .into_iter()
        .map(|account| (account["uid"].clone(), account["account_id"]["iban"].clone()))
        .collect();
    assert_eq!(
        parked,
        [(json!("uid-1"), json!(IBAN_1)), (json!("uid-2"), json!(IBAN_2))]
    );

    Ok(())
}

#[laravel::test(app = app_with_enable_banking)]
async fn a_lookup_that_fails_is_a_failed_exchange(app: Application) -> laravel::Result<()> {
    let quoting = |status| {
        http::response()
            .status(status)
            .json(json!({ "message": format!("No session {NEW_SESSION}") }))
    };
    let cut_short = || http::response().body(format!("{{\"session_id\":\"{NEW_SESSION}\""));
    let listing = || http::response().json(json!({ "accounts": ["uid-1"] }));
    for (lookup, details) in [
        (quoting(404), http::response().status(500)),
        (cut_short(), http::response().status(500)),
        (listing(), quoting(500)),
        (listing(), quoting(401)),
        (listing(), cut_short()),
        (listing(), http::response().json(json!("text"))),
        (http::response().json(json!({ "status": "AUTHORIZED" })), listing()),
    ] {
        BankingConnection::query().update().state_token(None::<String>).await?;
        let _provider = exchange(json!([]))
            .with("api.enablebanking.com/sessions/*", lookup)
            .with("api.enablebanking.com/accounts/*", details);
        let user = User::factory().onboarded().create().await?;
        let connection = connecting(&user).await?;
        let logs = Logs::capture();

        come_back(&app, &user)
            .await
            .assert_redirect_to(CONNECTIONS)
            .assert_session_has("error", "Failed to connect to your bank. Please try again.");

        let connection = fresh(&connection).await?;
        assert_eq!(connection.status, BankingConnectionStatus::Pending);
        assert!(connection.deleted_at.is_none() && connection.state_token.is_none());
        assert_never_logged(&logs, NEW_SESSION);
    }

    Ok(())
}

#[laravel::test(app = app_with_enable_banking)]
async fn an_exchange_answer_that_is_cut_short_stays_out_of_the_logs(app: Application) -> laravel::Result<()> {
    let _provider = http::fake().with(
        "api.enablebanking.com/sessions",
        http::response().body(format!("{{\"session_id\":\"{NEW_SESSION}\"")),
    );
    let user = User::factory().onboarded().create().await?;
    connecting(&user).await?;
    let logs = Logs::capture();

    come_back(&app, &user)
        .await
        .assert_session_has("error", "Failed to connect to your bank. Please try again.");
    assert_eq!(logs.reported().len(), 1);
    assert_never_logged(&logs, NEW_SESSION);

    Ok(())
}

#[laravel::test(app = app_with_enable_banking)]
async fn a_refused_exchange_shows_neither_its_session_nor_its_code(app: Application) -> laravel::Result<()> {
    for (status, code) in [
        (500, "UPSTREAM_FAILED"),
        (401, "UPSTREAM_FAILED"),
        (422, "Not a code"),
        (422, "SECRET1"),
    ] {
        BankingConnection::query().update().state_token(None::<String>).await?;
        let _provider = http::fake().with(
            "api.enablebanking.com/sessions",
            http::response().status(status).json(json!({
                "error": code,
                "message": format!("SECRET1 opened {NEW_SESSION}"),
                "session_id": NEW_SESSION,
            })),
        );
        let user = User::factory().onboarded().create().await?;
        connecting(&user).await?;
        let logs = Logs::capture();

        app.get("/open-banking/callback?code=SECRET1&state=state-1")
            .acting_as(&user)
            .await
            .assert_session_has("error", "Failed to connect to your bank. Please try again.");

        assert_never_logged(&logs, NEW_SESSION);
        assert_never_logged(&logs, "SECRET1");
        let refused = [logs.at(Level::ERROR), logs.at(Level::WARN)].concat();
        let answer = refused
            .iter()
            .find(|line| line.field("message") == Some("EnableBanking API error"))
            .expect("the answer's line");
        assert_eq!(answer.field("status"), Some(status.to_string().as_str()));
        assert_eq!(answer.field("path"), Some("/sessions"));
        assert_eq!(
            answer.field("body"),
            Some(if code == "UPSTREAM_FAILED" { code } else { "" })
        );

        let error = EnableBankingProvider::configured()
            .await?
            .create_session("SECRET1")
            .await
            .expect_err("a refusal");
        let shown = format!("{error} {error:?}");
        assert!(!shown.contains(NEW_SESSION) && !shown.contains("SECRET1"), "{shown}");
    }

    Ok(())
}

#[laravel::test(app = app_with_enable_banking)]
async fn an_account_whose_uid_is_blank_is_not_usable(app: Application) -> laravel::Result<()> {
    let queue = queue::fake();
    let provider = exchange(json!([])).with(
        "api.enablebanking.com/sessions/*",
        json!({ "accounts": ["  ", { "uid": " " }] }),
    );
    let user = User::factory().onboarded().create().await?;
    let connection = connecting(&user).await?;

    come_back(&app, &user).await.assert_redirect_to(CONNECTIONS);

    assert!(fresh(&connection).await?.deleted_at.is_some());
    assert!(
        provider
            .sent()
            .iter()
            .all(|request| !request.url().contains("/accounts/"))
    );
    drop(provider);

    let awaiting = awaiting_mapping(&user, &["  ", "uid-1"]).await?;
    assert_eq!(awaiting.mappable_pending_accounts().len(), 1);
    assert_eq!(awaiting.unmappable_pending_account_names().len(), 1);

    let _provider = session_of(&[("  ", Some(IBAN_2), "EUR"), ("new-1", Some(IBAN_1), "EUR")]);
    let connection = reconnecting(&user).await?;
    account(&connection, "old-1", Some(IBAN_1)).await?;
    let sibling = connection_of(&user, "sibling-session").await?;
    let siblings = account(&sibling, "old-2", Some(IBAN_2)).await?;

    come_back(&app, &user).await.assert_redirect_to(CONNECTIONS);

    assert_eq!(uid(&siblings).await?.as_deref(), Some("old-2"));
    queue.assert_pushed_times::<SyncBankingConnectionJob>(1);

    Ok(())
}

#[laravel::test(app = app_with_enable_banking)]
async fn a_bank_that_shares_no_accounts_is_named_and_let_go(app: Application) -> laravel::Result<()> {
    let queue = queue::fake();
    let message = "Joint Bank did not share any accounts through open banking. Not every account type is available this way — contact us if yours should be.";
    for (onboarded, revoke_status, path) in [
        (true, 200, "/settings/connections"),
        (true, 500, "/settings/connections"),
        (
            false,
            200,
            "/onboarding?step=create-account&connect_error=Joint%20Bank&connect_country=ES",
        ),
    ] {
        let provider = exchange(json!([])).with("api.enablebanking.com/sessions/*", move |request: &http::Request| {
            if request.method() == "DELETE" {
                http::response().status(revoke_status).json(json!({}))
            } else {
                http::response().json(json!({
                    "status": "AUTHORIZED",
                    "accounts": [{ "name": "Invented Holder" }],
                    "session_id": NEW_SESSION,
                }))
            }
        });
        let user = if onboarded {
            User::factory().onboarded().create().await?
        } else {
            User::factory().not_onboarded().create().await?
        };
        let connection = connecting(&user).await?;
        let logs = Logs::capture();

        come_back(&app, &user)
            .await
            .assert_redirect_to(format!("http://localhost{path}"))
            .assert_session_has("error", message);

        let connection = fresh(&connection).await?;
        assert!(connection.deleted_at.is_some());
        assert_eq!(connection.session_id, None);
        assert_eq!(revokes(&provider), 1);
        let described: Vec<_> = logs
            .at(Level::WARN)
            .into_iter()
            .filter(|line| line.field("message") == Some("EnableBanking session has no accounts"))
            .collect();
        assert_eq!(described.len(), 1, "{described:?}");
        for (field, value) in [
            ("stage", "lookup"),
            ("session_status", "AUTHORIZED"),
            ("accounts_count", "1"),
            ("accounts_type", "object"),
            ("keys", "accounts,session_id,status"),
        ] {
            assert_eq!(described[0].field(field), Some(value), "{field}");
        }
        let context = described[0].field("context").unwrap_or_default();
        assert!(context.contains("Joint Bank"), "{context}");
        assert_never_logged(&logs, NEW_SESSION);
        assert_never_logged(&logs, "Invented Holder");
    }
    queue.assert_nothing_pushed();

    Ok(())
}

async fn user_syncing_the_shared_uid(onboarded: bool) -> laravel::Result<(User, BankingConnection)> {
    let user = if onboarded {
        User::factory().onboarded().create().await?
    } else {
        User::factory().not_onboarded().create().await?
    };
    let sibling = connection_of(&user, "shared-session").await?;
    account(&sibling, "shared-uid", None).await?;

    Ok((user, sibling))
}

async fn awaiting_mapping(user: &User, uids: &[&str]) -> laravel::Result<BankingConnection> {
    let pending: Vec<Value> = uids
        .iter()
        .map(|uid| json!({ "uid": uid, "currency": "EUR", "name": uid }))
        .collect();
    create!(BankingConnection::factory().awaiting_mapping() {
        user_id: user.id,
        aspsp_name: "Joint Bank",
        aspsp_country: "ES",
        session_id: Some("shared-session".to_owned()),
        pending_accounts_data: json!(pending),
    })
    .await
}

async fn accounts_syncing(uid: &str) -> laravel::Result<u64> {
    Account::query()
        .filter(Account::external_account_id.eq(uid))
        .count()
        .await
}

async fn map(app: &Application, user: &User, connection: &BankingConnection, uids: &[&str]) -> TestResponse {
    let mappings: Vec<Value> = uids
        .iter()
        .map(|uid| json!({ "bank_account_uid": uid, "action": "create" }))
        .collect();

    app.post(format!("/open-banking/connections/{}/map-accounts", connection.id))
        .acting_as(user)
        .json(json!({ "mappings": mappings }))
        .await
}

#[laravel::test(app = app_with_enable_banking)]
async fn an_account_a_sibling_syncs_is_neither_offered_nor_accepted(app: Application) -> laravel::Result<()> {
    let _queue = queue::fake();
    let (user, _) = user_syncing_the_shared_uid(true).await?;
    let connection = awaiting_mapping(&user, &["shared-uid", "new-uid"]).await?;

    let page = app
        .get(format!("/open-banking/connections/{}/map-accounts", connection.id))
        .acting_as(&user)
        .await
        .assert_inertia();
    let offered = page.prop("bankAccounts").cloned().unwrap_or_default();
    assert_eq!(offered.as_array().map(Vec::len), Some(1));
    assert_eq!(offered[0]["uid"], "new-uid");

    map(&app, &user, &connection, &["shared-uid", "new-uid"])
        .await
        .assert_redirect_to(CONNECTIONS)
        .assert_session_has("success", "Bank account connected successfully.");
    assert_eq!(accounts_syncing("shared-uid").await?, 1);
    assert_eq!(accounts_syncing("new-uid").await?, 1);

    Ok(())
}

#[laravel::test(app = app_with_enable_banking)]
async fn a_connection_that_adds_nothing_to_a_siblings_is_dropped(app: Application) -> laravel::Result<()> {
    let queue = queue::fake();
    let provider = http::fake();
    let (user, sibling) = user_syncing_the_shared_uid(true).await?;

    let seen = awaiting_mapping(&user, &["shared-uid"]).await?;
    app.get(format!("/open-banking/connections/{}/map-accounts", seen.id))
        .acting_as(&user)
        .await
        .assert_redirect_to(CONNECTIONS)
        .assert_session_has("error", SYNCED_ELSEWHERE);

    let posted = awaiting_mapping(&user, &["shared-uid"]).await?;
    map(&app, &user, &posted, &["shared-uid"])
        .await
        .assert_redirect_to(CONNECTIONS)
        .assert_session_has("error", SYNCED_ELSEWHERE);

    for dropped in [&seen, &posted] {
        assert!(fresh(dropped).await?.deleted_at.is_some());
    }
    assert_eq!(fresh(&sibling).await?.status, BankingConnectionStatus::Active);
    assert_eq!(accounts_syncing("shared-uid").await?, 1);
    provider.assert_nothing_sent();
    queue.assert_nothing_pushed();

    Ok(())
}

#[laravel::test(app = app_with_enable_banking)]
async fn a_connection_with_accounts_of_its_own_outlives_an_empty_offer(app: Application) -> laravel::Result<()> {
    let _queue = queue::fake();
    let (user, _) = user_syncing_the_shared_uid(true).await?;
    let connection = awaiting_mapping(&user, &["shared-uid"]).await?;
    let own = account(&connection, "own-uid", None).await?;

    app.get(format!("/open-banking/connections/{}/map-accounts", connection.id))
        .acting_as(&user)
        .await
        .assert_redirect_to(CONNECTIONS);

    assert!(fresh(&connection).await?.deleted_at.is_none());
    assert_eq!(reread(&own).await?.banking_connection_id, Some(connection.id));
    assert_eq!(accounts_syncing("shared-uid").await?, 1);

    Ok(())
}

#[laravel::test(app = app_with_enable_banking)]
async fn an_api_key_connection_with_the_same_uid_hides_nothing(app: Application) -> laravel::Result<()> {
    let user = User::factory().onboarded().create().await?;
    let broker = create!(BankingConnection::factory().api_key_provider(BankingProvider::Wise) {
        user_id: user.id
    })
    .await?;
    account(&broker, "shared-uid", None).await?;
    let connection = awaiting_mapping(&user, &["shared-uid"]).await?;

    let page = app
        .get(format!("/open-banking/connections/{}/map-accounts", connection.id))
        .acting_as(&user)
        .await
        .assert_inertia();
    assert_eq!(
        page.prop("bankAccounts").and_then(Value::as_array).map(Vec::len),
        Some(1)
    );

    Ok(())
}

#[laravel::test(app = app_with_enable_banking)]
async fn a_first_connection_leaves_a_siblings_accounts_to_it(app: Application) -> laravel::Result<()> {
    for (onboarded, extra) in [(true, false), (false, false), (false, true)] {
        BankingConnection::query().update().state_token(None::<String>).await?;
        let queue = queue::fake();
        let mut listed = vec![("new-2", Some(IBAN_2), "EUR")];
        if extra {
            listed.push(("new-1", Some(IBAN_1), "EUR"));
        }
        let provider = session_of(&listed);
        let (user, sibling) = user_syncing_the_shared_uid(onboarded).await?;
        Account::query()
            .filter(Account::banking_connection_id.eq(sibling.id))
            .update()
            .iban(Some(IBAN_2.to_owned()))
            .await?;
        let connection = connecting(&user).await?;

        let response = come_back(&app, &user).await;

        assert_eq!(fresh(&sibling).await?.session_id.as_deref(), Some(NEW_SESSION));
        assert_eq!(revokes(&provider), 0);
        let created = connection.accounts().get().await?;
        if extra {
            assert_eq!(created.len(), 1);
            assert_eq!(created[0].external_account_id.as_deref(), Some("new-1"));
            queue.assert_pushed_times::<SyncBankingConnectionJob>(2);
        } else {
            response.assert_session_has("error", SYNCED_ELSEWHERE);
            assert!(created.is_empty());
            assert!(fresh(&connection).await?.deleted_at.is_some());
            queue.assert_pushed_times::<SyncBankingConnectionJob>(1);
        }
    }

    Ok(())
}

#[laravel::test(app = app_with_enable_banking)]
async fn the_onboarding_hub_does_not_offer_an_account_a_sibling_syncs(app: Application) -> laravel::Result<()> {
    let (user, _) = user_syncing_the_shared_uid(false).await?;
    awaiting_mapping(&user, &["shared-uid", "uid-a", "uid-b"]).await?;

    let page = app
        .get("/onboarding?step=create-account")
        .acting_as(&user)
        .await
        .assert_inertia();
    let offered: Vec<_> = page.prop("pendingMapping").cloned().unwrap_or_default()["accounts"]
        .as_array()
        .expect("accounts")
        .iter()
        .map(|account| account["uid"].clone())
        .collect();
    assert_eq!(offered, [json!("uid-a"), json!("uid-b")]);

    Ok(())
}
