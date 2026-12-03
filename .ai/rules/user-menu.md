---
paths:
  - 'resources/js/components/user-menu/**'
---

# User Menu

## One user menu model: upstream's shape, the fork's destinations
`use-user-menu-model.ts` builds the menu once for the desktop dropdown and the phone's sheet with its levels (upstream #1408, #1409, #1420). It lists the destinations the fork has and no others: no plan badge (`plan-badge.tsx`, `planLabel`, `isPro`), progress or achievements, or documentation; "Monthly summaries" opens the fork's `monthly-summary` route; Admin only with `auth.isAdmin`. Which Settings pages show (billing only with `subscriptionsEnabled`, the full import only with `features.fullImportSettings`) is `settingsVisibility()` in `lib/settings-visibility.ts`, shared with `layouts/settings/layout.tsx`, with `isDemoAccount` where upstream has `isSharedAccount` (the fork has none). Log out calls `clearKey()`, which upstream lost.
