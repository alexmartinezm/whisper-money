---
paths:
  - '{routes/web.php,routes/console.php,app/Features/*.php,app/Mcp/Servers/WhisperMoneyServer.php,app/Enums/SystemWidget.php,resources/js/providers/menu-item-provider.tsx}'
---

# Recurring Retired

## The fork's own recurring, runway and net worth projection model is retired: Forecast and the Recurring charges panel replace it
Owner decision, 2026-12-03: upstream's model wins. Gone: the recurring series and their detector, the `/recurring` page, the runway, the dashboard's net worth projection card, the three recurring emails and their switches, the `recurring:*` commands, the MCP tools `get_runway` and `list_recurring_series`, and the `RecurringTransactions` flag (a migration deleted its stored rows). What replaces it is upstream's: Forecast (`/forecast`, `get_forecast`), behind the `Forecast` flag, and the Transactions page's "Recurring charges" panel, behind `RecurringChargesInTransactions`. Everything named `RecurringCharge*`, `ForecastRecurring*`, `forecast_recurring_*` or `forecast.recurring-charges.*` is upstream's and stays. Do not bring back a `/recurring` route, either MCP tool, a `recurring:*` command, the `net-worth-projection` system widget or its `netWorthProjection` prop, or a `RecurringTransactions` flag. `tests/Feature/RecurringModelRetiredTest.php` pins each of these.
