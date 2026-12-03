---
paths:
  - 'app/{Rules/AssignableLabel.php,Services/Labels/**}'
---

# Labels

## ArchivedLabelGuard runs only once the label is known to be the caller's
`ArchivedLabelGuard::newlyAddedArchived()` looks the label up by id with no user or space scope and `message()` puts its name in the error. So it always runs after the ownership check: on the web `App\Rules\AssignableLabel` comes after `userOwned('labels')` in a `bail` chain (as in `BulkUpdateTransactionsRequest`), on the MCP and the API after the space check. Run first, a 422 would name another user's archived label.
