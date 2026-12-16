---
paths:
  - '{app/Actions/OpenBanking/**,app/Http/Controllers/OpenBanking/**,app/Models/BankingConnection.php}'
---

# Open Banking Models

## Open banking controllers, actions and the connection model: where their rules live
The action-required state has one writer in the sync job, `App\Actions\OpenBanking\RequireUserAction`, and its readers must agree: the rule is in `.ai/rules/jobs.md` ("A bank connection that needs its owner goes through RequireUserAction"), including why the failed-reconnect paths of `AuthorizationController` write the status themselves and send no mail. A bank logo that comes from a provider's response, a connection or a request is stored only through `App\Support\BankLogo`: the rule is in `.ai/rules/support.md`. The reconnect reminders (`scopeAwaitingReconnectReminder()`, the daily command and the one-off backfill) are in `.ai/rules/drip.md`. A column that `requiresUserAction()` or `actionRequiredReason()` starts reading must join the `get([...])` of `HandleInertiaRequests::bankConnectionIssuesFor()`: the rule is in `.ai/rules/middleware.md`.
