//! Every value of a query is filtered, as a list of the secret ones would miss the next.

use std::iter;
use std::sync::{Arc, LazyLock};
use std::time::Duration;

use regex::Regex;
use sentry::protocol::{Context, EnvelopeItem, Exception, Map, Value};
use sentry::{Envelope, Transport};

use crate::support::strings::rawurldecode;

pub const FILTERED: &str = "[Filtered]";

const LONGEST_NAME: usize = 64;

const BEFORE_A_SECRET: [&str; 8] = [
    "/reset-password",
    "/verify-email",
    "/email/verify",
    "/s",
    // Whoever has the payment's id can open its page.
    "/stripe/payment",
    "/payment_intents",
    "/sessions",
    "/api/webhooks",
];

static SEPARATOR: LazyLock<Regex> =
    LazyLock::new(|| Regex::new(r"(?i)[/\\;]|%(?:25)*(?:2f|5c|3b)").expect("a valid pattern"));

static REPEATED_ENCODING: LazyLock<Regex> = LazyLock::new(|| Regex::new("%(?:25)+").expect("a valid pattern"));

static LOCATION: LazyLock<Regex> =
    LazyLock::new(|| Regex::new(r#"(?i)(?:https?://|/)[^\s"<>`]+"#).expect("a valid pattern"));

#[must_use]
pub fn location(raw: &str) -> String {
    let (rest, fragment) = raw.split_once('#').map_or((raw, ""), |(rest, _)| (rest, "#[Filtered]"));
    let (address, values) = match rest.split_once('?') {
        Some((address, values)) => (address, format!("?{}", query(values))),
        None => (rest, String::new()),
    };

    format!("{}{values}{fragment}", path(&without_credentials(address)))
}

#[must_use]
pub fn query(raw: &str) -> String {
    let parameter = |parameter: &str| match parameter.split_once('=') {
        Some((name, _)) if is_plain_name(name) => format!("{name}={FILTERED}"),
        Some(_) => format!("{FILTERED}={FILTERED}"),
        None if parameter.is_empty() => String::new(),
        None => FILTERED.to_owned(),
    };

    raw.split('&').map(parameter).collect::<Vec<_>>().join("&")
}

#[must_use]
pub fn header(name: &str, value: &str) -> String {
    if name != "referer" {
        return text(value);
    }

    // Before parsing too, which resolves a `..` and with it the name that tells of a secret.
    match url::Url::parse(&location(value)) {
        Ok(url) if matches!(url.scheme(), "http" | "https") => location(url.as_str()),
        _ => FILTERED.to_owned(),
    }
}

fn text(raw: &str) -> String {
    LOCATION
        .replace_all(raw, |quoted: &regex::Captures<'_>| location(&quoted[0]))
        .into_owned()
}

fn is_plain_name(name: &str) -> bool {
    let name = rawurldecode(name);

    name.len() <= LONGEST_NAME
        && name
            .chars()
            .all(|letter| letter.is_ascii_alphanumeric() || "_-.[]".contains(letter))
}

fn without_credentials(address: &str) -> String {
    let Some((scheme, rest)) = address.split_once("://") else {
        return address.to_owned();
    };
    let (authority, path) = rest.split_at(rest.find('/').unwrap_or(rest.len()));
    let host = authority.rsplit('@').next().unwrap_or_default();

    format!("{scheme}://{host}{path}")
}

fn path(raw: &str) -> String {
    let mut filtered = String::with_capacity(raw.len());
    let mut passed = String::new();
    let mut is_secret = false;
    let mut start = 0;
    let separators = SEPARATOR.find_iter(raw).map(|found| found.range());
    for separator in separators.chain(iter::once(raw.len()..raw.len())) {
        let segment = &raw[start..separator.start];
        if !segment.is_empty() {
            filtered.push_str(if is_secret { FILTERED } else { segment });
            pass(&mut passed, segment);
            is_secret = is_secret || BEFORE_A_SECRET.iter().any(|before| passed.ends_with(before));
        }
        filtered.push_str(&raw[separator.clone()]);
        start = separator.end;
    }

    filtered
}

fn pass(passed: &mut String, segment: &str) {
    match fully_decoded(segment).as_str() {
        "." => {}
        ".." => passed.truncate(passed.rfind('/').unwrap_or_default()),
        segment => {
            passed.push('/');
            passed.push_str(&segment.to_ascii_lowercase());
        }
    }
}

fn fully_decoded(segment: &str) -> String {
    rawurldecode(&REPEATED_ENCODING.replace_all(segment, "%"))
}

/// A transport, because the SDK has no hook for a transaction and an event takes its trace's data
/// after ours.
pub struct FilteringTransport(pub Arc<dyn Transport>);

impl Transport for FilteringTransport {
    fn send_envelope(&self, envelope: Envelope) {
        let mut filtered = Envelope::new().with_headers(envelope.headers().clone());
        for mut item in envelope.into_items() {
            match &mut item {
                EnvelopeItem::Event(event) => {
                    filter_exceptions(&mut event.exception.values);
                    filter_trace(&mut event.contexts);
                }
                EnvelopeItem::Transaction(transaction) => {
                    filter_trace(&mut transaction.contexts);
                    for span in &mut transaction.spans {
                        filter_data(&mut span.data);
                    }
                }
                _ => {}
            }
            filtered.add_item(item);
        }

        self.0.send_envelope(filtered);
    }

    fn flush(&self, timeout: Duration) -> bool {
        self.0.flush(timeout)
    }

    fn shutdown(&self, timeout: Duration) -> bool {
        self.0.shutdown(timeout)
    }
}

fn filter_exceptions(exceptions: &mut [Exception]) {
    for message in exceptions.iter_mut().filter_map(|exception| exception.value.as_mut()) {
        *message = text(message);
    }
}

fn filter_trace(contexts: &mut Map<String, Context>) {
    if let Some(Context::Trace(trace)) = contexts.get_mut("trace") {
        filter_data(&mut trace.data);
    }
}

fn filter_data(data: &mut Map<String, Value>) {
    for (name, value) in data {
        if let Value::String(value) = value {
            match name.as_str() {
                "path" | "url.path" | "url" | "url.full" => *value = location(value),
                // The framework leaves its values out, and a `/` or a `?` there is SQL.
                "db.query.text" => {}
                _ => *value = text(value),
            }
        }
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn a_query_keeps_only_its_names() {
        let long = "n".repeat(LONGEST_NAME);
        for (raw, filtered) in [
            ("tab=all&token=secret", "tab=[Filtered]&token=[Filtered]"),
            ("", ""),
            ("abc", "[Filtered]"),
            ("=x", "=[Filtered]"),
            ("a=", "a=[Filtered]"),
            ("a=1&a=2", "a=[Filtered]&a=[Filtered]"),
            ("a=1&&b=2=3", "a=[Filtered]&&b=[Filtered]"),
            ("a[]=1&b%5Bc%5D=1", "a[]=[Filtered]&b%5Bc%5D=[Filtered]"),
            ("%zz=%ff", "[Filtered]=[Filtered]"),
            ("a+b=1&%C3%A9=1", "[Filtered]=[Filtered]&[Filtered]=[Filtered]"),
            (&format!("{long}=1"), &format!("{long}=[Filtered]")),
            (&format!("{long}n=1"), "[Filtered]=[Filtered]"),
        ] {
            assert_eq!(query(raw), filtered, "{raw}");
        }
    }

    #[test]
    fn a_location_keeps_all_but_its_secrets() {
        for (raw, filtered) in [
            ("http://localhost/accounts/42", "http://localhost/accounts/42"),
            ("http://localhost/accounts?", "http://localhost/accounts?"),
            ("/reset-password", "/reset-password"),
            ("/reset-password/", "/reset-password/"),
            ("/verify-email/42/hash", "/verify-email/[Filtered]/[Filtered]"),
            ("/email/verify/42/hash", "/email/verify/[Filtered]/[Filtered]"),
            ("/api/webhooks/42/token", "/api/webhooks/[Filtered]/[Filtered]"),
            ("/settings/email", "/settings/email"),
            ("/accounts/s;a/..", "/accounts/s;[Filtered]/[Filtered]"),
            ("/S/token/", "/S/[Filtered]/"),
            ("/s%2Ftoken%2fmore", "/s%2F[Filtered]%2f[Filtered]"),
            ("/a/../s/%ff%zz", "/a/../s/[Filtered]"),
            ("https://user:password@host/a#token", "https://host/a#[Filtered]"),
            ("https://[broken/s/token?a", "https://[broken/s/[Filtered]?[Filtered]"),
        ] {
            assert_eq!(location(raw), filtered, "{raw}");
        }
    }

    #[test]
    fn a_secret_path_written_another_way_is_still_filtered() {
        for path in [
            "/verify-email/%2F/token",
            "/verify-email/%252F/token",
            "/verify-email%2F42%2Ftoken",
            "/s%252Ftoken",
            "/s%25252ftoken",
            "/s%5Ctoken",
            &format!("/s%{}2Ftoken", "25".repeat(20_000)),
            &format!("/%{}73/token", "25".repeat(20_000)),
            "/s\\token",
            "//s//token",
            "/s/./token",
            "/s/../token",
            "/email/./verify/42/token",
            "/email/%2e/verify/42/token",
            "/email/other/../verify/42/token",
            "/email/other/%252E%252e/verify/42/token",
            "/../s/token",
            "/s;token",
            "/s;a=1/token",
            "/s%3Btoken",
            "/Reset-Password/token",
            "/%73/token",
            "/%2573/token",
            "/reset%2Dpassword/token",
            "/es/app/s/token",
            "/login/https://localhost/s/token",
        ] {
            for address in [path.to_owned(), format!("https://localhost{path}")] {
                let filtered = location(&address);
                assert!(!filtered.contains("token"), "{address}: {filtered}");
                assert!(filtered.contains(FILTERED), "{address}: {filtered}");
                assert!(
                    !text(&format!("no answer from {address}")).contains("token"),
                    "{address}"
                );
            }
            let referer = header("referer", &format!("https://localhost{path}"));
            assert!(!referer.contains("token"), "{path}: {referer}");
        }
    }

    #[test]
    fn a_text_keeps_all_but_the_secrets_of_the_urls_it_quotes() {
        for (raw, filtered) in [
            ("either/or? 3/4, a?b", "either/or? 3/4, a?b"),
            (
                "GET \"https://host/s/token\" failed: /x?a='b' (1)",
                "GET \"https://host/s/[Filtered]\" failed: /x?a=[Filtered] (1)",
            ),
        ] {
            assert_eq!(text(raw), filtered, "{raw}");
        }
    }

    #[test]
    fn a_referer_that_is_no_web_address_is_filtered_whole() {
        for referer in ["", "/s/token", "token", "token:secret", "about:client", "\u{fffd}"] {
            assert_eq!(header("referer", referer), FILTERED, "{referer}");
        }
        assert_eq!(header("referer", "https://host/a?b=c"), "https://host/a?b=[Filtered]");
        assert_eq!(header("referer", "https://host/\ts/token"), "https://host/s/[Filtered]");
        assert_eq!(header("x-original-url", "/s/token"), "/s/[Filtered]");
        assert_eq!(header("accept", "text/html,*/*;q=0.8"), "text/html,*/*;q=0.8");
    }
}
