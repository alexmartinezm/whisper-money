---
paths:
  - '{app/Http/Controllers/CashflowController.php,resources/js/**/cashflow/**}'
---

# Cashflow

## Cashflow's period follows the owner's today, sent by the server
`CashflowController` sends `today` (`User::localToday()`); `pages/cashflow/index.tsx` opens on the period holding it (`ownerToday()`) and hands it to `PeriodNavigation`, whose arrows and jump to the current period compare against it. Do not read `new Date()` for the current period there: `PeriodNavigation` falls back to the browser's day only when a caller leaves `today` out. The `today` prop is the fork's own; a sync that brings upstream's cashflow page or `PeriodNavigation` keeps it.
