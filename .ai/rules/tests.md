---
paths:
  - 'tests/**'
---

# Tests

## Upstream sync: a test prune from upstream is taken case by case, behind a guard
When upstream deletes tests as redundant, a case goes from the fork only when all four hold: upstream deleted it; the fork's text of the case is upstream's (a case the fork changed, renamed or added stays, and a fork-only file is never touched); it does not exercise something the fork does differently (the fixed adaptation points and the fork's own rules of `general.md`, and what the fork did not take, such as plans or the new onboarding); and another test here still makes every assertion it made, named by file and case, read in the fork and not assumed from upstream's PR. In doubt it stays. Several cases folded into one dataset are taken only when every folded case passes and no row or assertion is lost. A test of a one-off migration goes only when the migration here is upstream's. `tests/.pest/shards.json` stays the fork's (the `update-browser-shards` job refreshes it after the merge). Browser and vitest cases have no coverage measure, so the fourth point decides them alone; for Pest, compare the `crap4j-report` artifact of the PR's CI run with `main`'s: no method of `app/` may lose coverage. Why: upstream judges redundancy against its own code, and here the same case may be the only one covering fork behaviour (owner's decision, 2026-12-15, upstream #1586-#1588 and #1591-#1596).
