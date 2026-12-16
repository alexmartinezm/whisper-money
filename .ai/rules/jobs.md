---
paths:
  - 'app/Jobs/**'
---

# Jobs

## failed() runs on a fresh instance, not the one that ran handle()
The queue calls a job's `failed()` on a brand-new object: `CallQueuedHandler::failed()` does `unserialize($data['command'])` and only attaches the `Job` to it. So no property set during `handle()` is visible in `failed()` — a "did I already do X this run?" flag there is always its default, and a test that calls `$job->handle()` then `$job->failed()` on the same object will pass while doing nothing in production.

Coordinate the two halves through something durable instead (a row, a cache key) and write the test with a fresh `new TheJob(...)` before calling `failed()`. `$this->attempts()` does work in `failed()` — the Job instance is attached.

Bitten in #833, where a private bool flag was meant to stop `SyncBankingConnectionJob::failed()` re-logging a failure `handle()` had already recorded.

## A bank connection that needs its owner goes through RequireUserAction
Every path of `SyncBankingConnectionJob` that gives up on a connection (expired consent, a 401/403 from an API-key provider, the retry budget spent, a bank that keeps rejecting) calls `App\Actions\OpenBanking\RequireUserAction`: it writes `action_required_reason`, spends the retry budget unless the reason stays in the scheduled rotation, and sends `BankingConnectionActionRequiredEmail` once per break (the reason is cleared only by a successful sync or a reconnect). Never leave a connection Expired or Error for good by hand in the job, and never add a second mail: the banner (`HandleInertiaRequests::bankConnectionIssuesFor()`) and the reconnect reminders (`BankingConnection::scopeAwaitingReconnectReminder()`) select with `scopeRequiringUserAction()`, the connections page (`ConnectionController::index()`) reads `requiresUserAction()`, which `actionRequiredReason()` also calls, and the scope and the method must agree. By the owner's decision everyone in the fork has the paid value, and the fork has no per-provider `BankingProvider::planFeature()` (upstream's maps Enable Banking to `PlanFeature::BankAggregator` and every other provider to `PlanFeature::DirectIntegrations`), so upstream's `canUseFeature($provider->planFeature())` filter on these readers is dropped in every port; the fork does keep `PlanFeature` and `User::canUseFeature()`, with one `ConnectedAccounts` feature for every provider, and they only refuse anyone while `subscriptions.enabled` is on (`User::hasProPlan()`; the open banking gate is `HandlesSubscriptionGate`). The fork's own failed-reconnect paths in `AuthorizationController` (`recordWrongLogin()`, `handleAuthorizationError()`) set the status themselves and send no mail on purpose: the user is looking at the error.

## Jobs that bring history in bulk forget the kept recurring charges
`SyncBankingConnectionJob::forgetRecurringCharges()` (after a successful sync that is the connection's first or a full one, or that the Connect, Reconnect, AccountLinked or AccountMapping trigger started) and a finished `ProcessFullImportJob` call `RecurringCharges::forget()`: the Transactions page's Recurring charges panel reads charges kept for three days per user and space (upstream #1551), and history that arrives in bulk must not leave them frozen on what came before. A scheduled or a manual sync leaves them alone on purpose. A new job that brings history in bulk (an import, a first sync) forgets them as these two do. Which other writers forget, which do not and why is in forecast.md, "Recurring charges are kept three days per user and space".
