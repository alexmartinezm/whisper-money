---
paths:
  - 'resources/js/**/forecast/**'
---

# Js Forecast

## The forecast UI has no plan state and labels what it cannot read
Upstream's free-plan UI is not taken: no `LockedMonthCard`, upgrade dialog, padlock, dashed bar or `isPro` anywhere in `components/forecast` or `pages/forecast`. An account or line name goes through `accountLabel()` and `lineLabel()` in `lib/forecast/format.ts` ("Encrypted account", "Unnamed line"), never shown raw. "Today" and the months shown come from the server's props (the owner's day, `User::localToday()`), never `new Date()`.
