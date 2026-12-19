# Upstream sync: triage of an upstream PR

One job: given an upstream PR (whisper-money/whisper-money) newer than the last
sync point, decide what this fork does with it. The execution recipe (worktree,
cherry-pick, review, PR body) lives in the owner's sync tooling, outside this
repository; this page is only the decision, which is the part that goes wrong.
`evals/upstream-sync-triage` measures it.

Read `.ai/rules/general.md` first: its standing exclusions and fixed adaptation
points are the rules this page applies.

## The five answers

| Class | Meaning |
| --- | --- |
| `take` | `git cherry-pick -x` as is. |
| `port` | Taken, but adapted by hand onto the fork's own model. |
| `partial` | Taken, with named hunks left out (and said so in the PR body). |
| `skip` | Not taken at all. |
| `ask` | No rule covers it: the owner decides before anyone writes code. |

## Steps, each with its reason

1. **Check the PR against the standing exclusions in `general.md` and the
   decisions below.** Never reopen one without the owner, because each was a
   decision with a reason, and reopening it silently undoes it.
2. **Look at what the PR builds on.** If it builds on an upstream PR the fork did
   not take, it is `skip` (say which one), or it drags that PR in. Why: #1348 was
   left out because it needs the bulk balances endpoint of #1335, part of the
   broker imports that were waiting for a decision (fork PR #86).
3. **Look for hunks on things the fork does not have** (the notification bell,
   plans and upsell, PostHog events, onboarding, `resources/docs`, a class the
   fork never had). Leave those hunks out and take the rest: `partial`. Why: the
   rest of the PR is usually a real fix (#1422 lost only its bell hunks, #1251
   its `announce()`, #1164 its `BudgetService` hunk).
4. **Look for fork-owned files and fork rules** (`general.md` § fixed adaptation
   points; splits; budgets; `BalanceLookup` carry-forward; the owner's today;
   currency at two decimals; Sentry in the build; MCP destructive policy).
   Any of them makes it `port`, naming the rule. Why: taking upstream's file
   over a fork-owned one deletes fork behaviour that no test of upstream's
   covers.
5. **A fix for code the fork does not have is `skip`**, not `take`. Why: #1382
   pinned a clock for day and week logic the fork's `TrackLastActiveAt` never
   had (fork PR #86).
6. **What no rule covers is `ask`**, with a recommendation: a new feature area,
   copy that renames what users see, privacy text, a migration that deletes or
   transforms data, a new dependency or a runtime bump, billing, telemetry.
   Why: these change the product, and the owner chooses the product.
   Read "new feature area" narrowly (2026-12-06), and only after steps 1 to 5:
   a standing exclusion or a recorded decision always wins. Then a feature
   upstream ships in an
   area the fork already has (new projections, new settings, new notices, new
   columns and the copy that comes with them) is taken, as `take`, or `port`
   and `partial` when steps 3 and 4 apply. Why: in the fork's history every such
   feature was taken; the sync plans decide areas wave by wave, not per PR. Only
   a product change the fork has not chosen goes to the owner: one from the list
   above, or removing a page or feature users already have.
7. **`take` only when none of the above applies.** A `conflict` from the
   inventory means "does not apply alone", not "port": a commit that builds on an
   earlier candidate conflicts too until that one is taken.

## Decisions already taken (do not reopen)

Dated with the day the owner decided. Append new ones; never edit an old one,
mark it superseded instead.

- 2026-11-06 — PHP 8.5 stays out (upstream #1178, #1179; #1346 was replaced by
  the fork's own 8.4 security update, fork PR #83) while it fixes no advisory
  that the pinned 8.4 lacks. Revisit before 8.4's active support ends
  (2026-12-31).
- 2026-11-06 — No OpenAPI generator (`dedoc/scramble`, upstream #1227): no
  client uses a spec. Scramble docblock hunks in other PRs are left out (fork
  PRs #69, #74, #84, #91).
- 2026-11-06 — The transactions redesign is ported by its final state, so
  those ports may carry no `cherry picked from` trailer: the sync point in the
  owner's notes wins over the one the trailers suggest.
- 2026-11-25 — Splits follow upstream's model (`general.md`).
- 2026-11-16 — No plans anywhere: every plan check becomes the feature flag and
  everyone gets the paid value; locked months, upgrade dialogs and plan badges
  are left out (fork PRs #78, #93, #95).
- 2026-12-04 — Upstream's rename (#1464) was first left out (fork PR #97), then
  taken on the owner's decision (fork PR #101). Copy that renames what users
  see is `ask`, never `take`.
- 2026-12-03 — The admin panel (upstream #1425, #1429, #1433, #1434) is not
  taken; what builds on it (#1512, #1513) is `skip`. Recorded 2026-12-15.
- 2026-12-15 — No newsletter (upstream #1504, #1505, #1506, #1510): this is a
  private instance, and its screens live in the admin panel the fork did not
  take.
- 2026-12-15 — Recurring charges on the Transactions page ship to everyone, as
  upstream #1546: the `RecurringChargesInTransactions` flag is gone. The AI
  classification of #1453 stays out. Where upstream closes a write to its
  shared accounts with `block-shared`, the fork uses `block-demo`.
- 2026-12-15 — Upstream's test prune (#1586–#1588, #1591–#1596) is taken with
  a guard: a case goes only when upstream deleted it, the fork has it
  unchanged, it does not exercise something the fork does differently, and
  another test here still covers it; fork-only tests stay. A later prune from
  upstream is `ask`.
- 2026-12-19 — "My share" ships to everyone, as upstream #1669: the
  `TransactionShare` flag is gone, and so is the budget page's note about
  full-amount rows.

## Corrections made in past syncs

- 2026-11-25 — A PR was opened on upstream instead of the fork (see
  `docs/agents/README.md`). Pass `-R alexmartinezm/whisper-money`.
- 2026-12-03 — Code taken from upstream may import a helper from an upstream
  PR the fork did not take: bring that helper byte for byte and say so (fork
  PRs #91 item 8, #95 item 11), instead of rewriting it.
- 2026-12-03 — Upstream reads the browser's or the server's clock in places
  where the fork reads the owner's today; a port moves those reads to
  `User::localToday()` (fork PRs #91, #95).
