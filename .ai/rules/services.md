---
paths:
  - 'app/Services/Cashflow*.php'
  - app/Services/TransactionCsvExporter.php
---

# Services

## Cashflow figures: SQL aggregates
Cashflow figures (summary, sankey, trend, breakdown, forMonths, the expense split) come from CashflowAggregateQuery: rows are summed in SQL, a part of a split being a row like any other. Groups come in first-seen (transaction_date, id) order, compared as bytes. Budgets' label tracking needs the tracked label ids passed to the query (CashflowBudgetReserveService::trackedLabelIds()); stand-ins only carry those labels. Any change here must keep tests/Feature/CashflowEquivalenceTest.php and its golden file passing unchanged.

## CSV export: one row per transaction, counts are rows, encrypted cells empty
The export writes one row per transaction with upstream's header unchanged, a part of a split being a transaction of its own, so a re-import behaves like upstream's. Under a cashflow block filter the rows are read through CashflowBlockQuery::blockFilter(), the predicate the analysis drawer uses. GET api/transactions/count, X-Export-Rows and X-Encrypted-Descriptions count exported rows and must agree with the stream. Client-side encrypted fields (description_iv, notes_iv, an account's name_iv) are written empty, never ciphertext. Owner decision, 2026-10-25.
