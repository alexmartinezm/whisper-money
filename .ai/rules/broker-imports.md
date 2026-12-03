---
paths:
  - 'resources/js/lib/{broker-imports/**,transaction-import.ts}'
---

# Broker Imports

## Broker imports: the fork's guards and adaptation points
Upstream's broker importer with four fork changes a sync keeps: a file goes only to accounts in its currency (`cashAccountOptions()` and `portfolioAccountOptions()` in `broker-accounts.ts`; rows and balances are never converted); the portfolio series never goes to an account connected to a bank or a provider (`isBankConnected()` in `portfolioAccountOptions()`: it would overwrite the history the sync reported, which the sync never restores); a failure logs only the error's message, since console output lands in Sentry breadcrumbs and an HTTP error carries the balances it sent; `importTransactions()` in `lib/transaction-import.ts` keeps upstream's signature with the fork's body (automation rules run only with the user's key and decrypt a rule's note).
