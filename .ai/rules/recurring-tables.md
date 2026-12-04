---
paths:
  - '{app/Models/User.php,app/Models/UserSetting.php,tests/Feature/RecurringModelGuardTest.php,tests/Feature/RecurringModelRetiredTest.php,tests/Feature/RecurringTablesCascadeTest.php}'
---

# Recurring Tables

## The retired recurring model's tables and columns stay unread until a second PR drops them, and RecurringModelGuardTest keeps it so
`recurring_series`, `recurring_series_transaction`, the `user_settings` columns `notify_upcoming_recurring`, `notify_runway_shortfall`, `runway_alerted_low_on` and `notify_price_changes`, and `users.bank_aliases` stay in the database, with no reader or writer, until a second PR drops them with the owner's explicit OK that day. No application code names them except the `$hidden` lines of `User` and `UserSetting`, which keep the columns out of the shared props sent to the browser. `tests/Feature/RecurringModelGuardTest.php` scans `app`, `bootstrap`, `routes`, `config`, `database/factories`, `database/seeders`, `resources/js` and `resources/views` (the generated, git-ignored directories aside) and fails on any other mention, in snake, kebab or camel case: do not add an allowed line to get past it. The app's deletes are soft and the tables' foreign keys do the rest when a row goes for good, except a hard delete of a user whose series points at one of their accounts, which MySQL refuses until the table is dropped (`RecurringTablesCascadeTest`). The PR that drops them also deletes the guard, `RecurringTablesCascadeTest`, the `$hidden` lines and this rule.
