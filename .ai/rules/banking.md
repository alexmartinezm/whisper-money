---
paths:
  - 'app/Services/Banking/*Client.php'
  - 'app/Services/Banking/{EnableBankingProvider.php,Concerns/TranslatesTransportFailures.php}'
  - app/Services/Banking/EnableBankingProvider.php
---

# Banking

## Route a banking client's HTTP calls through TranslatesTransportFailures
A banking client must not let a transport failure escape raw. `SyncBankingConnectionJob::handleTemporaryError()` charges `consecutive_sync_failures` for anything that is not a `TransientBankingProviderException`, and running that budget out drops the connection out of every future scheduled sync silently, with no way back but reconnecting. A raw `ConnectionException` therefore turns a provider blip into a dead connection, and gets the user "an unexpected error occurred" instead of "temporarily unavailable".

Use `app/Services/Banking/Concerns/TranslatesTransportFailures.php`: implement `provider()`, build the request with `transportClient()` (it sets the read and connect timeouts), and wrap the call in `translateTransportFailures()`. A timeout and a 5xx become transient; 401/403/429 stay `RequestException` because the job acts on those.

Two traps:
- Put the translation **outside** any `retry(..., when: 429)`, never inside the callback — the `when` closure would receive the translated exception and the 429 retry would stop working.
- Cover every path. `BinanceClient::getTickerPrices()` used a separate public client and bypassed the signed-request helper.

`WiseClient` and `InteractiveBrokersClient` still carry their own inline copies of this logic (written before the trait existed, in #968/#970). Folding them in is an open follow-up — do not add a third hand-rolled copy.

## EnableBanking's connect flow goes through TranslatesTransportFailures, tagged with its operation
`EnableBankingProvider::getInstitutions()` and `startAuthorization()` (the bank picker and the authorization) wrap their request in `translateTransportFailures(..., operation: 'institutions' | 'authorization')`, so a timeout or a 5xx reaches the controllers as a `TransientBankingProviderException` they answer with a 503 and "try again in a moment". The `operation` argument exists in the trait for this. Upstream carries its own private copy, `translateOutage()`, in the same class: when a sync brings it, keep the trait and port upstream's change onto it; never add `translateOutage()` back.

## An unclassified Enable Banking 401/403 is the app's failure, tagged with the trait's operation names
`EnableBankingProvider::client()`, which every Enable Banking call goes through, throws `EnableBankingAppAuthenticationException` for a 401/403 that Enable Banking does not classify as the user's. The sync job never flags the connection or mails the user for it, with one exception: when a balance or transactions call was refused that way and the connection's session then reads back as no longer `AUTHORIZED`, `EnableBankingSyncer::expireWhenSessionRefused()` turns it into an `ExpiredBankingSessionException`, which the job does hand to its owner (`RequireUserAction`, `ConsentExpired`). `bootstrap/app.php` throttles its report to one an hour per status and operation. In the fork the connect flow's two operations carry the tags `TranslatesTransportFailures` already uses (`institutions`, `authorization`) instead of upstream's raw endpoint names: keep them when a sync touches this class, so one failure of the connect flow is filed under one name.

## Superseded 2026-12-16: what a spent retry budget does, and which failures a banking client lets through
Two sentences of "Route a banking client's HTTP calls through TranslatesTransportFailures" stopped being true with upstream #1658 and #1660; the rule itself stands: a banking client must not let a transport failure escape raw, and new code routes its calls through `TranslatesTransportFailures`. Since #1658 a spent retry budget is no longer silent: on the last attempt `SyncBankingConnectionJob::handleTemporaryError()` calls `recordTemporaryError()`, which hands the connection to `App\Actions\OpenBanking\RequireUserAction` with `BankingConnectionActionReason::SyncKeepsFailing`, so the owner gets one `BankingConnectionActionRequiredEmail`, the banner and the reconnect reminders, and the connections page offers Retry. A raw transport failure therefore ends in a mail asking the user to fix something that is not theirs, which makes the rule's conclusion stronger, not weaker. Since #1660 "401/403/429 stay `RequestException`" no longer holds for Enable Banking: a 401/403 that `EnableBankingProvider::isRejectedAppCredentials()` does not classify as the user's leaves the client as `EnableBankingAppAuthenticationException`, raised in the `throw` callback of `EnableBankingProvider::client()` before `translateTransportFailures()` sees it (tagged `institutions` or `authorization` in the connect flow); it is not a `RequestException`, so `isAuthError()` never reads it as the user's credentials, and `isNotTheUsersToFix()` keeps it from spending the retry budget. A 429, and the 401/403 the provider does classify (an expired or closed session, a PSU-action 403), still leave the client as `RequestException`.
