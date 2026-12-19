---
paths:
  - '{app/Http/Controllers/TransactionController.php,app/Http/Requests/UpdateTransactionRequest.php,app/Http/Requests/BulkUpdateTransactionsRequest.php,app/Http/Requests/Concerns/ValidatesTransactionShare.php,app/Features/TransactionShare.php}'
  - app/Http/Middleware/HandleInertiaRequests.php
  - app/Models/Transaction.php
---

# Features

## TransactionShare is the only gate of a row's own share; figures weigh by the datum, never by the flag
Upstream #1661-#1664. `transactions.ownership_percentage` (decimal(5,2); null follows the account's share) is written only by the web single edit (`TransactionController::update`) and the web bulk edit (`bulkUpdate`), through `ValidatesTransactionShare` on `UpdateTransactionRequest` and `BulkUpdateTransactionsRequest`, and only with the Pennant flag `TransactionShare` on: off by default, enabled per user with `feature:enable TransactionShare <email>`, never `all`, never in code, seeders or a shared test setup. With the flag off the field has no validation rule, so it never reaches validated data although the model lists it as fillable. A split copies it to its parts and a merge gives the original's back. API v1 and MCP neither write nor show it (no new field, no changed description; see api.md). Figures weigh every row by `coalesce(transactions.ownership_percentage, accounts.ownership_percentage, 100)` whether the flag is on or not: with no own share stored no figure changes, and `CashflowEquivalenceTest` and its golden file pass untouched. The prop `features.transactionShare` is read in the one `Feature::values()` call of `HandleInertiaRequests::resolveFeatureFlags()`. Pinned by `TransactionShareTest` and `TransactionShareGuardsTest`.

## Since upstream #1669 a row's own share is everyone's: no TransactionShare flag
Taken in the sync to #1689 (owner's decision, 2026-12-19). Supersedes, in 'TransactionShare is the only gate of a row's own share; figures weigh by the datum, never by the flag' above, everything about the flag: `app/Features/TransactionShare.php`, its Pennant checks and the `features.transactionShare` prop are gone, and every user sets a row's own share. `ValidatesTransactionShare` always gives `ownership_percentage` its rule (`nullable`, `numeric`, `between:0,100`, `decimal:0,2`) and `setsTransactionShare()` is `has('ownership_percentage')`, null included. The rest of that rule stands: only the web single edit and bulk edit write the share, a split copies it and a merge gives it back, API v1 and MCP neither write nor show it, and figures weigh by the datum. `resolveFeatureFlags()` reads `TransactionSplitting`, `CustomDashboards` and `Forecast` in its one `Feature::values()` call. Pinned by `TransactionShareTest` and `TransactionShareGuardsTest`.
