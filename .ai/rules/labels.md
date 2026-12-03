---
paths:
  - 'app/Services/Labels/**'
---

# Labels

## An archived label still counts everywhere; only adding it anew is refused
An archived label stays on whatever already carries it, and no reader filters by `labels.archived_at`: budgets and their tracking, cashflow, spending by label, search, filters and the export count it as before (pinned by `tests/Feature/ArchivedLabelsHistoryTest.php`). Only the write paths refuse adding it, through `ArchivedLabelGuard` (form requests via `App\Rules\AssignableLabel`; an automation rule skips it with `assignableLabelIds()`). Do not add an `archived_at` filter to a reader.

## ArchivedLabelGuard runs only once the label is known to be the caller's
`ArchivedLabelGuard::newlyAddedArchived()` looks the label up by id with no user or space scope and `message()` puts its name in the error. So it always runs after the ownership check: on the web after `userOwned('labels')` with `bail` (as in `BulkUpdateTransactionsRequest`), on the MCP and the API after the space check. Run first, a 422 would name another user's archived label.
