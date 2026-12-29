use std::collections::BTreeSet;
use std::sync::LazyLock;

use regex::Regex;
use serde_json::Value;

use crate::support::loose_casts;

#[must_use]
pub fn listed(session: &Value) -> Vec<&Value> {
    match &session["accounts"] {
        Value::Array(accounts) => accounts.iter().collect(),
        Value::Object(accounts) => accounts.values().collect(),
        _ => Vec::new(),
    }
}

#[derive(Clone, Copy, Debug)]
pub struct KnownAccount<'a> {
    pub iban: Option<&'a str>,
    pub currency: &'a str,
}

#[derive(Clone, Debug, PartialEq, Eq)]
pub struct SessionAccount {
    pub uid: String,
    pub iban: Option<String>,
    currency: Option<String>,
}

impl SessionAccount {
    fn of(account: &Value) -> Option<Self> {
        Some(Self {
            uid: usable_uid(account)?,
            iban: session_iban(account).map(ToOwned::to_owned),
            currency: account["currency"].as_str().map(ToOwned::to_owned),
        })
    }
}

/// An IBAN the session lacks is never paired by position: that bank account isn't in it, and taking
/// another one would import its transactions here. Only a session without any IBAN, which is a bank that
/// doesn't return them, is matched by position.
///
/// A currency only tells apart one IBAN listed twice, so a second round ignores it: an account created
/// while the bank reported "XXX" holds the user's own.
#[must_use]
pub fn match_accounts(
    accounts: &[KnownAccount],
    session_accounts: &[&Value],
    sibling_uids: &[String],
) -> Vec<Option<SessionAccount>> {
    let session_lists_ibans = session_accounts.iter().any(|account| session_iban(account).is_some());
    let mut matching = Matching {
        accounts,
        left: session_accounts
            .iter()
            .filter_map(|account| SessionAccount::of(account))
            .collect(),
        matched: vec![None; accounts.len()],
    };
    let same_iban = |account: &KnownAccount, offered: &SessionAccount| {
        let iban = normalized_iban(account.iban);
        iban.is_some() && iban == normalized_iban(offered.iban.as_deref())
    };

    matching.pair(|account, offered| same_iban(account, offered) && !currencies_differ(account, offered));
    matching.pair(same_iban);
    matching.left.retain(|offered| !sibling_uids.contains(&offered.uid));

    if session_lists_ibans {
        let without_iban = |account: &KnownAccount, offered: &SessionAccount| {
            normalized_iban(account.iban).is_none() && !currencies_differ(account, offered)
        };
        matching.pair(|account, offered| without_iban(account, offered) && offered.iban.is_none());
        matching.pair(without_iban);
    } else {
        matching.pair(|account, offered| !currencies_differ(account, offered));
    }

    matching.matched
}

struct Matching<'a> {
    accounts: &'a [KnownAccount<'a>],
    left: Vec<SessionAccount>,
    matched: Vec<Option<SessionAccount>>,
}

impl Matching<'_> {
    fn pair(&mut self, fits: impl Fn(&KnownAccount, &SessionAccount) -> bool) {
        let unmatched = self.accounts.iter().zip(&mut self.matched);
        for (account, matched) in unmatched.filter(|(_, matched)| matched.is_none()) {
            let Some(index) = self.left.iter().position(|offered| fits(account, offered)) else {
                continue;
            };
            let found = self.left.remove(index);
            self.left.retain(|offered| offered.uid != found.uid);
            *matched = Some(found);
        }
    }
}

#[must_use]
pub fn usable_uid(account: &Value) -> Option<String> {
    Some(&account["uid"])
        .filter(|uid| loose_casts::bool(uid))
        .and_then(loose_casts::string)
        .filter(|uid| !uid.trim().is_empty())
}

fn session_iban(account: &Value) -> Option<&str> {
    account["account_id"]["iban"]
        .as_str()
        .filter(|iban| !iban.trim().is_empty())
}

/// Check digits are not validated: dropping an IBAN that fails them would turn a known account into one
/// without an IBAN.
fn normalized_iban(iban: Option<&str>) -> Option<String> {
    let iban: String = iban?.split_whitespace().collect();

    (!iban.is_empty()).then(|| iban.to_uppercase())
}

/// "XXX" is ISO 4217's "no currency", which banks do send.
fn currencies_differ(account: &KnownAccount, offered: &SessionAccount) -> bool {
    let known = |currency: &str| {
        let currency = currency.trim().to_uppercase();
        (!currency.is_empty() && currency != "XXX").then_some(currency)
    };
    let currencies = (
        known(account.currency),
        known(offered.currency.as_deref().unwrap_or_default()),
    );

    matches!(currencies, (Some(own), Some(offered)) if own != offered)
}

static PROVIDER_CODE: LazyLock<Regex> = LazyLock::new(|| Regex::new(r"\A[A-Z0-9_]{1,64}\z").expect("a valid pattern"));
static FIELD_NAME: LazyLock<Regex> = LazyLock::new(|| Regex::new(r"\A[a-z_]{1,64}\z").expect("a valid pattern"));

/// A value of the provider's that may be logged: anything else could be a credential.
#[must_use]
pub fn provider_code(text: &str) -> Option<String> {
    PROVIDER_CODE.is_match(text).then(|| text.to_owned())
}

/// The only trace of why a bank shared nothing. It is logged, so it holds no value but the status.
#[derive(Debug, PartialEq, Eq)]
pub struct SessionShape {
    pub session_status: Option<String>,
    pub accounts_count: usize,
    pub accounts_type: String,
    pub keys: String,
}

impl SessionShape {
    #[must_use]
    pub fn of(session: &Value) -> Self {
        let accounts = listed(session);
        let types: BTreeSet<&str> = accounts.iter().map(|account| json_type(account)).collect();
        let keys: BTreeSet<&str> = session
            .as_object()
            .into_iter()
            .flat_map(|fields| fields.keys().map(String::as_str))
            .filter(|key| FIELD_NAME.is_match(key))
            .collect();

        Self {
            session_status: session["status"].as_str().and_then(provider_code),
            accounts_count: accounts.len(),
            accounts_type: if types.is_empty() {
                "none".to_owned()
            } else {
                joined(types)
            },
            keys: joined(keys),
        }
    }
}

fn joined(names: BTreeSet<&str>) -> String {
    names.into_iter().collect::<Vec<_>>().join(",")
}

const fn json_type(value: &Value) -> &'static str {
    match value {
        Value::Null => "null",
        Value::Bool(_) => "boolean",
        Value::Number(_) => "number",
        Value::String(_) => "string",
        Value::Array(_) => "array",
        Value::Object(_) => "object",
    }
}

#[cfg(test)]
mod tests {
    use serde_json::json;

    use super::*;

    #[test]
    fn an_iban_match_beats_a_sibling_claim_and_a_position_does_not() {
        let session = json!({ "accounts": [
            { "uid": "claimed", "currency": "EUR", "account_id": { "iban": "ES01" } },
        ] });
        let claimed = ["claimed".to_owned()];
        let matched = |iban| {
            let account = KnownAccount { iban, currency: "EUR" };
            match_accounts(&[account], &listed(&session), &claimed)[0]
                .as_ref()
                .map(|found| found.uid.clone())
        };

        assert_eq!(matched(Some("es 01")).as_deref(), Some("claimed"));
        assert_eq!(matched(None), None);
    }

    #[test]
    fn a_session_shape_names_types_and_keys_but_no_values() {
        assert_eq!(
            SessionShape::of(&json!({ "status": "AUTHORIZED", "accounts": ["secret", { "name": "secret" }] })),
            SessionShape {
                session_status: Some("AUTHORIZED".to_owned()),
                accounts_count: 2,
                accounts_type: "object,string".to_owned(),
                keys: "accounts,status".to_owned(),
            }
        );
        let odd = SessionShape::of(&json!({ "accounts": null, "status": "0a1b-secret", "0a1b-secret": 1 }));
        assert_eq!(odd.accounts_type, "none");
        assert_eq!((odd.session_status, odd.keys.as_str()), (None, "accounts,status"));
    }
}
