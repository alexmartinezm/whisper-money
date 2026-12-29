//! The Enable Banking authorization flow: the steps `fixtures/open-banking-authorization.json` took
//! for random users (the bank picker, starting, renewing and reconnecting an authorization, the
//! bank's callback), taken again here from the same rows with the provider giving the same replies,
//! comparing each response, what was sent to the provider, the rows left and the sync jobs queued.
//! No provider is reached.

use crate::support;
use std::collections::HashMap;

use crate::support::provider_replay::{
    DepartedRows, Departure, compared, fake_replying, missing_model_message, page_of, put_row, row_of, rows,
};
use crate::support::replay;
use app::jobs::banking::SyncBankingConnectionJob;
use app::models::User;
use base64::Engine;
use base64::engine::general_purpose::URL_SAFE_NO_PAD;
use laravel::http::client as http;
use laravel::queue;
use laravel::str::Uuid;
use laravel::testing::prelude::*;
use laravel::time::Timestamp;
use serde_json::{Value, json};

const FIXTURE: &str = include_str!("fixtures/open-banking-authorization.json");

const WRONG_LOGIN: &str = "This bank login does not cover the accounts on this connection, so the connection was left as it was. Try again with the login you used for them.";
const NOT_COMPLETED: &str = "We could not complete the connection with your bank. Please try again later.";

type Status = &'static str;
type IsRevoked = bool;

/// Recorded taking the accounts over by position, or failing on one without a uid. A session a sibling
/// took is not revoked.
const WRONG_LOGINS: &[(Status, IsRevoked, &[Departure])] = &[
    (
        "error",
        true,
        &[
            (0, 0, 1),
            (0, 4, 2),
            (0, 19, 0),
            (0, 20, 2),
            (0, 33, 1),
            (0, 41, 2),
            (0, 42, 1),
            (0, 63, 1),
            (0, 70, 3),
            (0, 72, 0),
            (0, 92, 1),
            (0, 101, 1),
            (1, 3, 2),
            (1, 4, 4),
            (1, 15, 0),
            (1, 17, 5),
            (1, 23, 1),
            (1, 26, 1),
            (1, 39, 2),
        ],
    ),
    ("error", false, &[(0, 27, 0), (1, 10, 4)]),
    ("expired", true, &[(0, 2, 2), (0, 52, 3), (0, 64, 0), (1, 32, 1)]),
    ("expired", false, &[(0, 11, 0)]),
];

type AccountIndex = usize;
type Uid = Option<&'static str>;
type Iban = Option<&'static str>;
type Matched = (AccountIndex, Uid, Iban);
type Unlinked = usize;

/// Recorded as a plain success that took over another account's uid and IBAN by position.
const MATCHED_OTHERWISE: &[(Departure, Unlinked, &[Matched])] = &[
    (
        (0, 30, 2),
        2,
        &[
            (0, None, Some("ES003104")),
            (1, None, None),
            (2, Some("uid-b"), Some("ES003102")),
        ],
    ),
    ((0, 36, 1), 1, &[(1, None, Some("ES003701"))]),
    ((0, 53, 3), 1, &[(0, None, Some("ES005403"))]),
    ((0, 55, 0), 1, &[]),
    ((0, 66, 0), 2, &[]),
    ((0, 68, 5), 2, &[(9, None, Some("ES006902"))]),
    (
        (0, 73, 2),
        1,
        &[(3, Some("uid-a"), Some("ES007403")), (4, None, Some("ES007401"))],
    ),
    ((0, 97, 2), 1, &[(0, None, Some("ES009802"))]),
    ((0, 105, 0), 1, &[]),
    (
        (0, 108, 2),
        1,
        &[(0, None, Some("ES0010901")), (1, Some("uid-b"), Some("ES0010902"))],
    ),
    ((1, 8, 1), 1, &[(0, Some("uid-e"), Some("ES7537")), (1, None, None)]),
    ((1, 13, 1), 1, &[(2, None, Some("ES0012402")), (3, Some("uid-d"), None)]),
    (
        (1, 17, 3),
        2,
        &[
            (0, Some("uid-c"), Some("ES0012803")),
            (1, None, Some("ES0012801")),
            (2, None, Some("ES0012802")),
        ],
    ),
    ((1, 19, 2), 1, &[]),
    (
        (1, 34, 1),
        1,
        &[(0, None, Some("ES0014502")), (1, Some("uid-a"), Some("ES3560"))],
    ),
    ((1, 35, 1), 1, &[(1, None, Some("ES0014602"))]),
    (
        (1, 36, 3),
        1,
        &[(2, Some("uid-b"), Some("ES2686")), (3, None, Some("ES0014701"))],
    ),
    (
        (1, 38, 1),
        2,
        &[(1, Some("uid-a"), Some("ES0014904")), (2, None, Some("ES0014902"))],
    ),
];

/// Recorded as an error, which no longer offers a reconnect once the consent has lapsed.
const LAPSED_CONSENT: Departure = (1, 16, 1);

const UNREADABLE_SESSION: Departure = (1, 27, 0);

/// A connection the wrong login left in Error starts again as Pending, recorded as an Active one renewing.
const REAUTHORIZED_AFTER_A_WRONG_LOGIN: Departure = (1, 15, 3);

fn departed(at: Departure, step: &Value, before: &Value, onboarded: bool) -> Option<Value> {
    let mut expected = step.clone();
    if let Some((status, revoked, _)) = WRONG_LOGINS.iter().find(|(.., steps)| steps.contains(&at)) {
        expect_wrong_login(&mut expected, before, onboarded, (status, *revoked));
    } else if let Some((_, unlinked, accounts)) = MATCHED_OTHERWISE.iter().find(|(step, ..)| *step == at) {
        expect_matched(&mut expected, *unlinked, accounts);
    } else if at == LAPSED_CONSENT {
        let id = &answered(step, before)["id"];
        let mut connection = row_of(&step["effects"], "connections", id)
            .expect("the connection")
            .clone();
        connection["status"] = json!("expired");
        put_row(&mut expected["effects"], "connections", connection);
    } else if at == UNREADABLE_SESSION {
        let connection = answered(step, before);
        expected["response"] = refusal(step, connection, onboarded, NOT_COMPLETED);
        let mut connection = row_of(&step["effects"], "connections", &connection["id"])
            .expect("the connection")
            .clone();
        connection["state_token"] = Value::Null;
        put_row(&mut expected["effects"], "connections", connection);
    } else if at == REAUTHORIZED_AFTER_A_WRONG_LOGIN {
        let id = step["uri"].as_str().and_then(|uri| uri.split('/').nth(3));
        let mut connection = row_of(&step["effects"], "connections", &json!(id))
            .expect("the connection")
            .clone();
        connection["status"] = json!("pending");
        connection["error_message"] = Value::Null;
        put_row(&mut expected["effects"], "connections", connection);
    } else {
        return None;
    }

    Some(expected)
}

fn answered<'a>(step: &Value, before: &'a Value) -> &'a Value {
    let uri = step["uri"].as_str().unwrap_or_default();
    let connections = before["connections"].as_array().expect("connections");
    let named = connections.iter().find(|row| {
        let state = row["state_token"].as_str().map(|token| format!("state={token}"));
        state.is_some_and(|state| uri.split(['?', '&']).any(|part| part == state))
    });
    let found = || {
        connections.iter().find(|row| {
            let after = row_of(&step["effects"], "connections", &row["id"]);
            row["status"] == "pending" && after.is_some_and(|after| after["status"] != "pending")
        })
    };

    named.or_else(found).expect("the connection answered")
}

fn refusal(step: &Value, connection: &Value, onboarded: bool, message: &str) -> Value {
    let (bank, country) = (&connection["aspsp"][0], &connection["aspsp"][1]);
    if step["signed_in"] != true {
        return json!({ "status": 200, "page": {
            "component": "open-banking/connection-complete",
            "props": { "status": "error", "message": message, "bank": if onboarded { &Value::Null } else { bank } },
        } });
    }
    let location = if onboarded {
        "http://localhost/settings/connections".to_owned()
    } else {
        let bank = bank.as_str().unwrap_or_default().replace(' ', "%20");
        let country = country.as_str().unwrap_or_default();
        format!("http://localhost/onboarding?step=create-account&connect_error={bank}&connect_country={country}")
    };

    json!({ "status": 302, "location": location, "flash": { "success": null, "error": message } })
}

fn expect_wrong_login(expected: &mut Value, before: &Value, onboarded: bool, (status, revoked): (&str, bool)) {
    let mut connection = answered(expected, before).clone();
    let id = connection["id"].clone();
    expected["response"] = refusal(expected, &connection, onboarded, WRONG_LOGIN);
    if revoked {
        let session = expected["answers"][0]["json"]["session_id"]
            .as_str()
            .expect("a session");
        let mut revocation = expected["sent"][0].clone();
        revocation["method"] = json!("DELETE");
        revocation["url"] = json!(format!("https://api.enablebanking.com/sessions/{session}"));
        revocation["body"] = Value::Null;
        expected["sent"].as_array_mut().expect("requests").push(revocation);
    }
    expected["jobs"]
        .as_array_mut()
        .expect("jobs")
        .retain(|job| job[0] != id);

    connection["status"] = json!(status);
    connection["error_message"] = json!(WRONG_LOGIN);
    connection["state_token"] = Value::Null;
    connection["deleted"] = json!(false);
    if connection["broken_at"].is_null() {
        connection["broken_at"] = json!("2026-12-01 10:00:00");
    }
    put_row(&mut expected["effects"], "connections", connection);
    for account in before["accounts"].as_array().expect("accounts") {
        if account["banking_connection_id"] == id {
            put_row(&mut expected["effects"], "accounts", account.clone());
        }
    }
}

fn expect_matched(expected: &mut Value, unlinked: usize, accounts: &[Matched]) {
    let message = match unlinked {
        1 => "Reconnected, but 1 account no longer syncs. Review it in Synced accounts.",
        2 => "Reconnected, but 2 accounts no longer sync. Review them in Synced accounts.",
        _ => unreachable!("no recorded reconnect leaves out {unlinked}"),
    };
    let response = &mut expected["response"];
    if response["page"].is_null() {
        response["flash"] = json!({ "success": null, "error": message });
    } else {
        response["page"]["props"]["status"] = json!("error");
        response["page"]["props"]["message"] = json!(message);
    }
    for (index, uid, iban) in accounts {
        let account = &mut expected["effects"]["accounts"][*index];
        account["external_account_id"] = json!(uid);
        account["iban"] = json!(iban);
    }
}

fn fixture() -> Value {
    serde_json::from_str(FIXTURE).expect("the fixture")
}

fn without_subscriptions() -> Application {
    support::with_enable_banking(app::testing::configure())
        .with_env("SUBSCRIPTIONS_ENABLED", "false")
        .create()
}

fn with_subscriptions() -> Application {
    support::with_enable_banking(app::testing::configure())
        .with_env("SUBSCRIPTIONS_ENABLED", "true")
        .create()
}

/// A JWT's part, decoded, or null.
fn jwt_part(token: &str, index: usize) -> Value {
    token
        .split('.')
        .nth(index)
        .and_then(|part| URL_SAFE_NO_PAD.decode(part).ok())
        .and_then(|bytes| serde_json::from_slice(&bytes).ok())
        .unwrap_or(Value::Null)
}

/// What a step sent to the provider, as the fixture records it.
fn sent(request: &http::Request, known: &[String]) -> Value {
    let token = request
        .header("authorization")
        .unwrap_or_default()
        .trim_start_matches("Bearer ");
    let mut claims = jwt_part(token, 1);
    let lifetime = match (claims["exp"].as_i64(), claims["iat"].as_i64()) {
        (Some(exp), Some(iat)) => json!(exp - iat),
        _ => json!(0),
    };
    if let Some(claims) = claims.as_object_mut() {
        claims.remove("iat");
        claims.remove("exp");
    }
    let mut body = if request.method() == "GET" {
        Value::Null
    } else {
        serde_json::from_slice(request.body()).unwrap_or(Value::Null)
    };
    if let Some(state) = body["state"].as_str()
        && !known.iter().any(|token| token == state)
    {
        body["state"] = json!(format!("random:{}", state.len()));
    }

    json!({
        "method": request.method().as_str(),
        "url": request.url(),
        "body": body,
        "accept": request.header("accept"),
        "jwt": { "header": jwt_part(token, 0), "claims": claims, "lifetime": lifetime },
    })
}

/// What the browser would see of a response, as the fixture records it.
fn seen(response: &laravel::testing::TestResponse) -> Value {
    let status = response.status().as_u16();
    let mut seen = json!({ "status": status });
    let text = response.text();
    if let Some(location) = response.header("location") {
        seen["location"] = json!(location);
        seen["flash"] = json!({
            "success": response.session("success").cloned().unwrap_or(Value::Null),
            "error": response.session("error").cloned().unwrap_or(Value::Null),
        });
    } else if let Some(page) = page_of(&text) {
        let props = &page["props"];
        let mut picked = serde_json::Map::new();
        for key in ["status", "message", "bank"] {
            if let Some(value) = props.get(key) {
                picked.insert(key.to_owned(), value.clone());
            }
        }
        seen["page"] = json!({ "component": page["component"], "props": picked });
    } else if status < 500 {
        seen["json"] = serde_json::from_str(&text).unwrap_or(Value::Null);
    }

    seen
}

/// Names rows a step made in the order they appear, as the fixture does.
#[derive(Default)]
struct Labels(HashMap<String, String>);

impl Labels {
    fn connection(&mut self, id: &str, known: &[String]) -> String {
        if known.iter().any(|known| known == id) {
            return id.to_owned();
        }
        let next = self.0.len();
        self.0
            .entry(id.to_owned())
            .or_insert_with(|| format!("new-connection-{next}"))
            .clone()
    }
}

/// The rows of the users the flow reads and writes, as the fixture records them.
async fn effects(user_ids: &[String], known: &[String], labels: &mut Labels) -> laravel::Result<Value> {
    let users = user_ids
        .iter()
        .map(|id| format!("'{id}'"))
        .collect::<Vec<_>>()
        .join(", ");
    let connections = rows(format!(
        "SELECT CAST(JSON_ARRAYAGG(JSON_OBJECT('id', id, 'user_id', user_id, 'provider', provider, \
         'authorization_id', authorization_id, 'state_token', state_token, 'session_id', session_id, \
         'aspsp', JSON_ARRAY(aspsp_name, aspsp_country, aspsp_logo), 'status', status, \
         'valid_until', DATE_FORMAT(valid_until, '%Y-%m-%d %H:%i:%s'), 'error_message', error_message, \
         'consecutive_sync_failures', consecutive_sync_failures, \
         'broken_at', DATE_FORMAT(broken_at, '%Y-%m-%d %H:%i:%s'), 'action_required_reason', action_required_reason, \
         'pending_accounts_data', pending_accounts_data, \
         'deleted', deleted_at IS NOT NULL)) AS CHAR) FROM banking_connections WHERE user_id IN ({users})"
    ))
    .await?;
    let mut connections: Vec<Value> = connections
        .into_iter()
        .map(|mut row| {
            let id = labels.connection(row["id"].as_str().unwrap_or_default(), known);
            row["id"] = json!(id);
            if let Some(token) = row["state_token"].as_str()
                && !known.iter().any(|known| known == token)
            {
                row["state_token"] = json!(format!("random:{}", token.len()));
            }
            row["deleted"] = json!(row["deleted"].as_i64() == Some(1) || row["deleted"] == json!(true));
            row
        })
        .collect();
    connections.sort_by(|a, b| a["id"].as_str().cmp(&b["id"].as_str()));

    let accounts = rows(format!(
        "SELECT CAST(JSON_ARRAYAGG(JSON_OBJECT('id', accounts.id, 'banking_connection_id', banking_connection_id, \
         'external_account_id', external_account_id, 'name', accounts.name, 'type', type, \
         'currency_code', currency_code, 'iban', iban, \
         'bank', IF(bank_id IS NULL, NULL, COALESCE(banks.name, 'missing')))) AS CHAR) \
         FROM accounts LEFT JOIN banks ON banks.id = accounts.bank_id WHERE accounts.user_id IN ({users})"
    ))
    .await?;
    let mut accounts: Vec<Value> = accounts
        .into_iter()
        .map(|mut row| {
            let id = row["id"].as_str().unwrap_or_default().to_owned();
            if !known.contains(&id) {
                row["id"] = json!(format!(
                    "new:{}:{}",
                    row["external_account_id"].as_str().unwrap_or_default(),
                    row["name"].as_str().unwrap_or_default()
                ));
            }
            if let Some(connection) = row["banking_connection_id"].as_str().map(ToOwned::to_owned) {
                row["banking_connection_id"] = json!(labels.connection(&connection, known));
            }
            row
        })
        .collect();
    accounts.sort_by(|a, b| a["id"].as_str().cmp(&b["id"].as_str()));

    let mut banks = rows(
        "SELECT CAST(JSON_ARRAYAGG(JSON_OBJECT('name', name, 'logo', logo)) AS CHAR) FROM banks WHERE user_id IS NULL"
            .to_owned(),
    )
    .await?;
    banks.sort_by(|a, b| a["name"].as_str().cmp(&b["name"].as_str()));

    Ok(json!({ "connections": connections, "accounts": accounts, "banks": banks }))
}

#[derive(Default)]
struct Tally {
    users: usize,
    steps: HashMap<String, usize>,
    statuses: HashMap<u64, usize>,
    provider_requests: usize,
    jobs: usize,
    missing_models: usize,
    mismatches: Vec<String>,
}

async fn replay_group(app: &Application, index: usize) -> laravel::Result<Tally> {
    replay_scenarios(app, index, |_| true).await
}

async fn replay_scenarios(app: &Application, index: usize, only: impl Fn(usize) -> bool) -> laravel::Result<Tally> {
    let fixture = fixture();
    let group = &fixture["groups"][index];
    app.travel_to("2026-12-01T10:00:00Z".parse::<Timestamp>()?);
    let queue = queue::fake();
    let mut tally = Tally::default();

    let scenarios = group["scenarios"].as_array().expect("scenarios").iter().enumerate();
    for (number, scenario) in scenarios.filter(|(number, _)| only(*number)) {
        let mut sql = vec![json!("DELETE FROM banks")];
        sql.extend(scenario["sql"].as_array().expect("inserts").iter().cloned());
        replay(&json!(sql)).await?;
        tally.users += 1;
        let user_id: Uuid = scenario["user"].as_str().expect("a user").parse()?;
        let user = User::query()
            .filter(User::id.eq(user_id))
            .first()
            .await?
            .expect("the user");
        let other_id = scenario["other"].as_str().expect("the other user").to_owned();
        let known: Vec<String> = serde_json::from_value(scenario["known"].clone())?;
        let mut labels = Labels::default();
        let user_ids = [user_id.to_string(), other_id.clone()];
        let mut departed_rows: Option<DepartedRows> = None;
        let mut before = effects(&user_ids, &known, &mut labels).await?;
        let mut recorded_before = before.clone();

        for (step_number, step) in scenario["steps"].as_array().expect("steps").iter().enumerate() {
            laravel::cache::flush().await?;
            let op = step["op"].as_str().expect("an op");
            *tally.steps.entry(op.to_owned()).or_default() += 1;
            let label = format!("group {index}, scenario {number}, step {step_number} ({op})");
            let fake = fake_replying(&step["answers"]);
            let pushed_before = queue.pushed::<SyncBankingConnectionJob>().len();
            let recorded_step = step;
            let mut expected = step.clone();
            if let Some(departed_rows) = &mut departed_rows {
                expected["effects"] = departed_rows.over(&step["effects"], &recorded_before);
            }
            if let Some(departure) = departed((index, number, step_number), &expected, &before, user.is_onboarded()) {
                departed_rows = Some(DepartedRows::between(&departure["effects"], &step["effects"]));
                expected = departure;
            }
            let step = &expected;

            let uri = step["uri"].as_str().expect("a uri");
            let mut request = if step["method"] == "POST" {
                app.post(uri)
            } else {
                app.get(uri)
            }
            .header("Accept", "application/json");
            if !step["body"].is_null() {
                request = request.json(step["body"].clone());
            }
            if step["signed_in"] == true {
                request = request.acting_as(&user);
            }
            let response = request.await;

            let recorded = &step["response"];
            *tally
                .statuses
                .entry(recorded["status"].as_u64().unwrap_or_default())
                .or_default() += 1;
            let requests: Vec<Value> = fake.sent().iter().map(|request| sent(request, &known)).collect();
            tally.provider_requests += requests.len();
            compared(
                &format!("{label} sent"),
                &json!(requests),
                &step["sent"],
                &mut tally.mismatches,
            );
            let effects = effects(&user_ids, &known, &mut labels).await?;
            let mut rust = seen(&response);
            if let Some(id) = rust["json"]["connection_id"].as_str().map(ToOwned::to_owned) {
                rust["json"]["connection_id"] = json!(labels.connection(&id, &known));
            }
            if let Some(location) = rust["location"].as_str() {
                let location = labels
                    .0
                    .iter()
                    .fold(location.to_owned(), |location, (id, label)| location.replace(id, label));
                rust["location"] = json!(location);
            }
            if missing_model_message(&rust, recorded) {
                tally.missing_models += 1;
            } else {
                compared(&label, &rust, recorded, &mut tally.mismatches);
            }
            let jobs: Vec<Value> = queue.pushed::<SyncBankingConnectionJob>()[pushed_before..]
                .iter()
                .map(|job| {
                    json!([
                        labels.connection(&job.banking_connection.id.to_string(), &known),
                        job.trigger,
                        job.full_sync,
                    ])
                })
                .collect();
            tally.jobs += jobs.len();
            compared(
                &format!("{label} jobs"),
                &json!(jobs),
                &step["jobs"],
                &mut tally.mismatches,
            );
            compared(
                &format!("{label} effects"),
                &effects,
                &step["effects"],
                &mut tally.mismatches,
            );
            recorded_before = recorded_step["effects"].clone();
            before = step["effects"].clone();
        }
    }

    Ok(tally)
}

fn assert_matches(tally: &Tally) {
    assert!(tally.users >= 20, "only {} users compared", tally.users);
    assert!(
        tally.mismatches.is_empty(),
        "{} mismatches over {} users, steps {:?}:\n{}",
        tally.mismatches.len(),
        tally.users,
        tally.steps,
        tally.mismatches.join("\n")
    );
    eprintln!(
        "{} users, steps {:?}, statuses {:?}, {} provider requests, {} sync jobs: 0 mismatches \
         ({} missing models named only by PHP)",
        tally.users, tally.steps, tally.statuses, tally.provider_requests, tally.jobs, tally.missing_models
    );
}

#[laravel::test(app = without_subscriptions)]
async fn the_authorization_flow_answers_as_recorded(app: Application) -> laravel::Result<()> {
    assert_matches(&replay_group(&app, 0).await?);

    Ok(())
}

#[laravel::test(app = without_subscriptions)]
async fn a_departure_that_answers_500_is_a_mismatch(app: Application) -> laravel::Result<()> {
    support::fail_queries(|sql| sql.starts_with("select exists") && sql.contains("from `accounts`"));

    let tally = replay_scenarios(&app, 0, |number| number == 0).await?;

    let status = "group 0, scenario 0, step 1 (callback).status: actual 500 recorded 302";
    assert!(
        tally.mismatches.iter().any(|mismatch| mismatch == status),
        "{:?}",
        tally.mismatches
    );

    Ok(())
}

/// With subscriptions on: who is sent to the paywall or to billing instead of the bank.
#[laravel::test(app = with_subscriptions)]
async fn the_authorization_flow_behind_the_paywall_answers_as_recorded(app: Application) -> laravel::Result<()> {
    assert_matches(&replay_group(&app, 1).await?);

    Ok(())
}
