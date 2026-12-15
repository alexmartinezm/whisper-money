---
paths:
  - app/Http/Middleware/HandleInertiaRequests.php
---

# Middleware

## features.fullImportSettings: on Settings pages for everyone, on every page only with the Forecast flag
`features.fullImportSettings` is shared on Settings pages for everyone and on every page only with the Forecast flag (the user menu lists the Settings pages); never on every page for everyone, which would cost each user a query per page once the import window is closed. Its value stays `User::canSeeFullImportSettings()`: the `FULL_IMPORT_ENABLED` window, or an import that can still be undone. The flags the props share (`Forecast` included) are read in the one `Feature::for($user)->values([...])` call of `resolveFeatureFlags()`: a new flag joins that list rather than adding a lookup; `ForecastFlagOffTest` counts one read of the flags per page.

## bankConnectionIssues: the user's own connections, every column the reason reads, no plan filter
`bankConnectionIssuesFor()` reads `requiringUserAction()` over the user's own connections and shares `reason` (`actionRequiredReason()`) and `action` (`userAction()`). Its `get([...])` must list every column those methods read (`status`, `valid_until`, `consecutive_sync_failures`, `action_required_reason`, `provider`): a missing one makes the reason silently wrong instead of failing. Upstream also leaves out providers the user's plan lacks (`canUseFeature($provider->planFeature())`); the fork never takes that filter, because by the owner's decision everyone in it has the paid value and it has no per-provider `BankingProvider::planFeature()` (its `PlanFeature::ConnectedAccounts` covers every provider and only refuses anyone while `subscriptions.enabled` is on).
