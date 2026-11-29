# Transaction splits

A split follows upstream's model: `TransactionSplitter` replaces a transaction with 2–20 child transactions (parts) that carry `split_parent_id`, and soft-deletes the original, which keeps its bank ids and fingerprint so a sync or a re-import does not bring it back. Merging any part soft-deletes every part and restores the original with the category it had. A part cannot be split again or deleted on its own, and its date, account, amount and currency are locked everywhere; on `/api/v1` and MCP its description and counterparties are locked too, while the app lets a part's description be renamed (unless it is still encrypted on the device). Its category, labels and notes stay editable. Splitting is gated by the `TransactionSplitting` flag; merging never is.

A split moves the original's rows in archived budgets to the parts, and a merge moves the parts' rows back, so an archived budget keeps exactly what it counted (`SplitBudgetRows`); live budgets are reassigned once the split or merge commits.

A part is an ordinary transaction to everything that reads transactions: lists, filters, day totals, the CSV export, budgets, cashflow, analytics, the public API, MCP and the incremental sync count, list and add it up as a row, under its own category and labels. Only the readers that reason about what the bank moved (recurring detection, card statements, import history, duplicate checks) read the original instead, through `Transaction::movements()`.

## API contract

`POST /api/v1/transactions/{id}/split` takes the parts and answers `201` with them, each a transaction with its `split_parent_id`:

```json
{
  "splits": [
    { "amount": -6000, "category_id": "food-uuid", "label_ids": ["label-uuid"] },
    { "amount": -4000 }
  ]
}
```

`category_id` and `label_ids` are optional and must be the caller's own in the space; a part takes no other field (`422` under `splits.N`: "A part takes only amount, category_id and label_ids.") and a label at most once ("A label can only be given once per part."), though several parts may share one. The amounts must add up to the original and share its sign (`422` under `splits`); a part is a `422` under `transaction`; `403 splitting_disabled` while the flag is off. `POST /api/v1/transactions/{part-id}/merge-splits` takes no body and answers the original.

## MCP writes

`split_transaction` takes `transaction_id` and `splits` (parts of `amount`, optional `category_id` and `label_ids`, any of the space's categories and labels; no other field, and a label at most once per part, with the same messages as `/api/v1`) and returns `split_into` and the `parts`. `merge_transaction_splits` takes the id of any part and returns the original. Both tools are marked destructive. `update_transaction` refuses a part's core fields and `delete_transaction` refuses a part. Splitting follows the `TransactionSplitting` flag; merging stays available while it is off. OAuth connections can use write tools under the current MCP policy; Sanctum tokens need the `mcp:write` ability.

## Feature flag

`App\Features\TransactionSplitting` is enabled by default in this fork. Laravel Pennant can disable split creation per user: the app's split endpoint and `/api/v1` answer `403`, and MCP `split_transaction` an error. Merging is never gated. A `splits` field sent to the app's transaction create or update is ignored. The Inertia feature prop hides the split row action.

## What is left of the earlier model

Until 2026-11 a split was one row with category lines in `transaction_splits`, and every reader expanded the row into its lines. `transactions:convert-legacy-splits` turned each of those into parts, keeping the lines on the trashed original. Nothing reads the lines any more, and the conversion command is gone with the readers its checks compared against. What stays until the table is dropped in a later release:

- The table `transaction_splits`, the `TransactionSplit` model and `Transaction::legacySplitLines()`. A row that still had lines would read as one whole row in its own category, so no live row may carry them: the conversion left none.
- `transactions:audit-splits`, which runs nightly with `--fail-on-invalid` and reads trashed rows too.
- The guards on the categories the lines name: such a category cannot be deleted or change type, and undoing a full import keeps it. So a category used by a converted split cannot be deleted or change type until the lines are dropped.
- Merging a converted split deletes its lines. Soft-deleting a transaction, or its account, keeps them, and force-deleting it removes them through the foreign key.

Going back from parts to lines is no longer a command. It needs the release before this one, where `transactions:convert-legacy-splits --undo` still exists and the readers still expand lines; the lines themselves are untouched, so that stays possible until the table is dropped.
