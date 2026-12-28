---
paths:
  - '**'
  - 'chatgpt-app-submission.json'
  - 'rust/src/services/demo/**'
---

# ChatGPT submission

OpenAI runs the test cases it has stored against openai-review@whisper.money, and they can't be edited any more (the old form is gone, and a migrated plugin can't replace them). So the `test_cases` in `chatgpt-app-submission.json` mirror what OpenAI has, and `Dataset::review()` is shaped to them: euros, a Cash account, a few Uber rides misfiled under "Shopping" (few enough to move in one turn), every ledger account bank-imported. `REVIEW_PASSWORD` must stay the stored one. Changing either side means running the cases in ChatGPT against the other: tell the user.

# This fork (alexmartinezm/whisper-money)

- 2026-12-28 — Never deploy, publish or report to upstream. CI builds and publishes to the fork's own registry only, and the owner deploys by hand, because this is a private instance: upstream's deploy job, Coolify apps, registry, Sentry and PostHog aren't ours. A sync that brings any of them back leaves those hunks out. `TELEMETRY_ENABLED` and `VITE_POSTHOG_ENABLED` are off unless set, no key, DSN or reporting host of upstream's is a default, and the Sentry token enters `Dockerfile.rust` only as an optional BuildKit secret, never as an `ARG` or `ENV`: `tests/js/fork-image.test.ts` and `resources/js/vite-config.test.ts` hold it.
- 2026-12-28 — The conversion from the PHP database must turn no notification or email on: it sets `notify_monthly_summary`, `notify_achievements` and `notify_marketing` to off, because upstream's columns would otherwise start mails the PHP app never sent.
- 2026-12-28 — Keep the fork's own features, which upstream doesn't have, because the owner chose to: changing a budget's categories and labels, a one-off amount for one budget month (`budget_periods.regular_allocated_amount`), planning a budget's next period, the global monthly summary, leaving an account out of net worth (`accounts.include_in_net_worth`), Forecast's transfer adjustments (`forecast_transfer_adjustments`) with the transfers that follow an income, and `list_balances` over MCP. No sync drops one of these, or its columns and table, without asking the owner.
