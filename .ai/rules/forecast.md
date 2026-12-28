---
paths:
  - 'rust/src/services/forecast/**'
  - 'rust/src/http/handlers/forecast/**'
  - 'rust/src/models/forecast_transfer_adjustment.rs'
  - 'rust/tests/forecast*.rs'
  - 'resources/js/lib/forecast/**'
  - 'resources/js/components/forecast/**'
  - 'tests/Fixtures/forecast-*.json'
---

# Forecast

Both sections are the fork's own: upstream lands every usual transfer whole on one day at its median, and shows it read-only. When a sync brings hunks on the files named here, keep these.

## A transfer that follows income moves with it, in both engines

Made after a false strong alert on an account every income passes through: the month's transfers, landed whole at their median, fell before the income they moved.

**What marks a pair.** `income_ledger.rs` matches, over the complete months the median is taken from (never the month in progress), every transfer of the history against the income that had landed in the account it leaves, each unit of income once.

- A transfer reaches the income of the 3 days up to it and, only when it moves some of that on, the income that waited up to 10 days for it: a day's income no transfer of its pair has gone by since, taken whole. Never widen the 3 days on their own: a fixed transfer some days after the pay, with no income of its own day, is a standing order, and following it would land it in the other account days before it arrives.
- The pair follows when the middle one of the months it moved something took nothing beyond that income (the higher middle one of two). One odd month in three is left out, as a median leaves it out; taking more as a habit keeps the pair at its median, so a shortfall it causes still shows. Never loosen this to a share of the amount covered: it hides the part that is not income.
- Its share is the income it moved on over what came in, in millionths. A transfer of the first days after the learnt months counts for the share only, never as a month of its own.
- The history read starts 20 days before those months, twice a transfer's reach, so a transfer from just before them takes its own income and not what a learnt transfer moved.
- Only a pair that leaves an account the forecast includes, and never one that pays a credit card or a loan: that money is owed.

**Money coming back does not unmark it.** `transfers::moves_by_pair()` then keeps the two ways as two pairs instead of netting them, so what comes back is an estimate of its own, at its own median and day. A pair neither way of which follows income, or whose following way has no median of its own to carry the share, is netted as upstream does.

**How it is projected.** `TransferEstimate::income_share_ppm` and `income_pending` (what the income of the last days still has to see move) become `ProjectionInput::following_transfers`. `following::derive()` works the occurrences out at the start of `projector::project()`, and `following.ts` does the same in `project.ts`, so an edit of the income on the page moves what follows it. An income that does not come is not swept.

- `plan.rs` hands the definitions over even when the horizon has no income to move, so an income added on the page is followed. It also puts the occurrences in the input, marked `follows_income`, for the readers that rebuild an input without the definitions (the total of several accounts, a selection that leaves the source out). `rest_of_month.rs` derives again over what is still pending.
- `followsIncome`, `followingTransfers`, `fromMonth` and `untilMonth` are only sent when they say something, so any other forecast keeps upstream's shape and its recorded fixtures.
- The income's tenth of the band counts, in `pessimistic_min` only, on the estimated income those transfers leave behind. `band` stays whole and a total never narrows it.
- A share is split so no product passes 2^53 (`following::share_of()`), which keeps the two engines equal on any amount.

**With a simulation.** `plan::build_simulating()` schedules the simulated lines' income with the rest, so a simulated income is moved on too. `simulation_verdict::accounts_moved()` adds the accounts that reaches, for the cards, the verdict and the baseline.

`tests/Fixtures/forecast-following-parity.json` keeps the two engines in step, read by `rust/tests/forecast_following_parity.rs` and `following-parity.test.ts`. The cases are in `forecast_income_following.rs` and `forecast_income_ledger.rs`.

## A usual transfer takes the user's word, laid over the estimates before the income schedule

Made after a contribution the user had stopped kept drawing a strong alert and a suggested transfer, and a routine moved to another account stayed on the old one, for the three months the history takes to forget either.

`forecast_transfer_adjustments` keeps what the user says under the pair of accounts the history is on (`TransferEstimate::learnt_pair()`), over a range of months, one thing per row: the month's figure (`amount`, zero stops it) or the accounts it moves between instead. For a month, the row that covers it and starts latest counts, the figure and the accounts each on their own.

- `transfer_adjustments::apply()` runs in `plan.rs` between `transfers::estimate()` and the income schedule, so the page, the stored alerts, the suggested transfer, `get_forecast` and the cash-flow card agree. Never apply it inside `transfers::estimate()` or in a presenter: the history is learnt whole, and an adjustment does nothing once its pair's median is zero.
- A transfer that follows income takes no figure (its amount is a share of each income: the request refuses one, `apply()` leaves a stored one aside) and keeps the account its income lands in. Stopped, it has no definition that month, so the income stays where it landed with the whole of its band. `income_following::definitions()` gives one definition per run of months it moves in.
- A moved transfer keeps its day, figure, share and pending, and carries a key of its own (`transfer-estimate:from:to:learntFrom:learntTo`): a row next to what the new accounts already move, never merged into it. In the month in progress it counts what already went between the new accounts, each payment once, unless an estimate of theirs counts it. The page gets what is left uncounted as the `uncountedMoves` prop, and a moved row's own part as `countedAfterMove`, so the sheet's preview discounts it as the server will.
- An adjusted estimate stays in the plan even at zero, so its row stays on the page to be undone.
- The endpoints name the transfer by its pair in the body and look it up among the ones learnt for the user in the active space now (`transfer_adjustment_writer::learnt()`), 404 otherwise. An account it is moved to is one the forecast includes or one of its own two, in the same currency. Writes take the source account's row as a lock before reading the side left alone.
- The row's `transfer` is only sent when the transfer follows income or the user adjusted it. `transferDetails()` in `transfer-edits.ts` reads any other from its row.
- Starting over deletes the rows, and the backtest leaves out a user who has any.

If upstream ships its own way to change an estimated transfer, take upstream's and move these rows to it. The cases are in `rust/tests/forecast_transfer_adjustments.rs`; `transfer-edits.ts` mirrors `apply()` for the sheet's preview only.
