---
paths:
  - '{routes/web.php,routes/console.php,app/Features/*.php,app/Mcp/Servers/WhisperMoneyServer.php,app/Enums/SystemWidget.php,resources/js/providers/menu-item-provider.tsx}'
---

# Recurring Retired

## The fork's own recurring, runway and net worth projection model is retired: Forecast and the Recurring charges panel replace it
Owner decision, 2026-12-03: upstream's model wins. Gone: the recurring series and their detector, the `/recurring` page, the runway, the dashboard's net worth projection card, the three recurring emails and their switches, the `recurring:*` commands, the MCP tools `get_runway` and `list_recurring_series`, and the `RecurringTransactions` flag (a migration deleted its stored rows). What replaces it is upstream's: Forecast (`/forecast`, `get_forecast`), behind the `Forecast` flag, and the Transactions page's "Recurring charges" panel, behind `RecurringChargesInTransactions`. Everything named `RecurringCharge*`, `ForecastRecurring*`, `forecast_recurring_*` or `forecast.recurring-charges.*` is upstream's and stays. Its storage is gone too: a migration dropped the tables `recurring_series` and `recurring_series_transaction`, the `user_settings` columns `notify_upcoming_recurring`, `notify_runway_shortfall`, `runway_alerted_low_on` and `notify_price_changes`, and `users.bank_aliases`, rows included; its `down()` rebuilds the structure only, never the data. Do not bring back a `/recurring` route, either MCP tool, a `recurring:*` command, the `net-worth-projection` system widget or its `netWorthProjection` prop, a `RecurringTransactions` flag, or any of those tables and columns. `tests/Feature/RecurringModelRetiredTest.php` pins each of these.

## Superseded 2026-12-16: the Recurring charges panel is no longer behind RecurringChargesInTransactions
The section above says the Transactions page's "Recurring charges" panel sits behind `RecurringChargesInTransactions`. Since upstream #1546 (owner decision, 2026-12-15) that flag class is gone and the panel ships to every user who reaches the Transactions page; its two writes carry `block-demo`. See forecast.md. Do not bring the class back, and never add a `/recurring` route or the fork's old recurring model because the panel lost its flag: everything else that section retires stays retired.
