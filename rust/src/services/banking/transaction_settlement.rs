//! Whether an Enable Banking payload is the settled delivery of a transaction or an earlier,
//! un-settled form of the same one.
//!
//! Banks signal it in one of two fields, never both: `status` gates the import in the transaction
//! sync, `bank_transaction_code` is canonicalized into the content hash of the fingerprint.

use serde_json::Value;

/// Statuses of a delivery that has not settled: pending, a card hold, scheduled, cancelled and
/// rejected. The settled `BOOK` copy, or nothing at all for the last two, comes later.
const UNSETTLED_STATUSES: [&str; 5] = ["PDNG", "HOLD", "SCHD", "CNCL", "RJCT"];

const AWAITING_SETTLEMENT_STATUSES: [&str; 3] = ["PDNG", "HOLD", "SCHD"];

/// Banks, by lowercased name, known to send the booked copy under the id its pending one carried. A
/// bank joins only once its ids are seen to survive settlement: elsewhere both copies would be kept.
const REDELIVERS_UNDER_THE_SAME_ID: [&str; 1] = ["revolut"];

/// The un-posted form of a card payment, and the settled form of the same purchase: N26 flips this
/// one field between its two deliveries.
const PENDING_CARD_CODE: [&str; 2] = ["MCRD", "UPCT"];
const SETTLED_CARD_CODE: [&str; 2] = ["CCRD", "POSD"];

/// Whether the bank is handing over a delivery that has not settled, so the sync waits for the
/// booked copy instead of storing both.
#[must_use]
pub fn is_unsettled(data: &Value) -> bool {
    data["status"]
        .as_str()
        .is_some_and(|status| UNSETTLED_STATUSES.contains(&status))
}

/// An un-settled delivery imported early must have its booked copy dedupe against its row, or the
/// purchase is kept twice.
#[must_use]
pub fn waits_for_settlement(data: &Value, bank_name: Option<&str>, identified_by_upstream_id: bool) -> bool {
    let imported_early = identified_by_upstream_id
        && bank_name.is_some_and(|name| REDELIVERS_UNDER_THE_SAME_ID.contains(&name.to_lowercase().as_str()))
        && data["status"]
            .as_str()
            .is_some_and(|status| AWAITING_SETTLEMENT_STATUSES.contains(&status));

    is_unsettled(data) && !imported_early
}

/// The settled form of a card payment code, so the un-posted delivery of a purchase hashes as the
/// settled one does. Any other code stays as it is, still telling transactions apart.
#[must_use]
pub fn canonical_card_code(code: [String; 2]) -> [String; 2] {
    if code == PENDING_CARD_CODE {
        SETTLED_CARD_CODE.map(ToOwned::to_owned)
    } else {
        code
    }
}
