---
paths:
  - '{app/Http/Controllers/TransactionController.php,app/Http/Requests/UpdateTransactionRequest.php,app/Http/Requests/BulkUpdateTransactionsRequest.php,app/Http/Requests/Concerns/ValidatesTransactionShare.php}'
  - app/Http/Middleware/HandleInertiaRequests.php
  - app/Models/Transaction.php
---

# Features

## A row's own share is every user's, written only by the web edits; figures weigh by the datum
Upstream #1661-#1664 and #1669 (taken with no flag, the owner's decision, 2026-12-19). `transactions.ownership_percentage` (decimal(5,2); null follows the account's share) is written only by the web single edit (`TransactionController::update`) and the web bulk edit (`bulkUpdate`), through `ValidatesTransactionShare` on `UpdateTransactionRequest` and `BulkUpdateTransactionsRequest`, for every user. The trait always gives the field its rule (`nullable`, `numeric`, `between:0,100`, `decimal:0,2`; 0 is "none of it is mine", null resets the row to its account's share), and `setsTransactionShare()` is `has('ownership_percentage')`, null included. A split copies it to its parts and a merge gives the original's back. API v1 and MCP neither write nor show it (no new field, no changed description). Figures weigh every row by `coalesce(transactions.ownership_percentage, accounts.ownership_percentage, 100)`: with no own share stored no figure changes, and `CashflowEquivalenceTest` and its golden file pass untouched. `HandleInertiaRequests::resolveFeatureFlags()` reads `TransactionSplitting`, `CustomDashboards` and `Forecast` in its one `Feature::values()` call. Pinned by `TransactionShareTest` and `TransactionShareGuardsTest`.
