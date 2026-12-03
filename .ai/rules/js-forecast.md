---
paths:
  - 'resources/js/{**/forecast/**,components/*/forecast-*.tsx,hooks/use-forecast-*.ts,types/forecast*.ts}'
---

# Js Forecast

## The forecast UI has no plan state and labels what it cannot read
Upstream's free-plan UI is not taken: no `LockedMonthCard`, upgrade dialog, padlock, dashed bar or `isPro` in the forecast page, its components, the dashboard's alert notice or the Cashflow card. A name is never shown raw: an account's goes through `accountLabel()` ("Encrypted account") and a line's through `lineLabel()` ("Unnamed line"), both in `lib/forecast/format.ts`, unless the server already labelled it (`ForecastItem::displayName()` for the Cashflow card's lines, `ForecastAlertCauses::labelled()` for an alert's causes). "Today" and the months shown come from the server's props (the owner's day, `User::localToday()`), never `new Date()`.
