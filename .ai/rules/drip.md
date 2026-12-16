---
paths:
  - '{app/Console/Commands/SendBankReconnect*.php,app/Jobs/Drip/SendBankReconnectEmailJob.php}'
---

# Drip

## Reconnect reminders: the drip switch, no plan filter, and a backfill that is never scheduled
`email:bank-reconnect` runs daily and reminds 3 and 10 days after `broken_at` through the drip pipeline, so `mail.drip_emails_enabled` turns it off. `email:bank-reconnect-backfill` is a one-off: never schedule it, and run it only on the owner's word, `--dry-run` first, because it queues one mail per user covering that user's connections still awaiting a reminder (`scopeAwaitingReconnectReminder()`: still needing their owner, not replaced by an active connection to the same bank, not the demo account's) that broke at least 10 days ago and were not already reminded at the 10-day step. The fork drops upstream's plan filter in `dueConnections()` and has no `User::scopeExcludingSharedAccounts()`: `BankingConnection::scopeAwaitingReconnectReminder()` leaves the demo account out by `app.demo.email`, as the other drip commands do. `routes/console.php` is the fork's own schedule: a sync adds only the line it brings, never upstream's list.
