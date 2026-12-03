---
paths:
  - resources/js/providers/menu-item-provider.tsx
---

# Providers

## The mobile bar holds five items, six only with Recurring and no Forecast
`getMainNavItems()` marks what the bar leaves out with `mobile: false` and `getMobileNavItems()` drops it. With `features.forecast`, Forecast takes Accounts' place (Accounts becomes the first tile of the user menu's sheet); with `recurringTransactions` as well, Recurring leaves the bar too and the sheet lists it after the Organize rows (`recurring` in `use-user-menu-model.ts`), so the bar keeps upstream's five. With `recurringTransactions` alone it has six, as before; more would not fit a 360px phone. `menu-item-provider.test.ts` covers each combination of the two flags. The Recurring item goes with the wave that retires the fork's recurring model.
