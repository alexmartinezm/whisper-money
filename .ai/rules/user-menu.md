---
paths:
  - 'resources/js/{layouts/settings/layout.tsx,lib/settings-visibility.ts,components/nav-user.tsx,components/user-menu/**}'
---

# User Menu

## One user menu model: upstream's shape, the fork's destinations
`use-user-menu-model.ts` builds the menu once for the desktop dropdown and the phone's sheet with its levels (upstream #1408, #1409, #1420); `nav-user.tsx` renders one or the other. It lists the destinations the fork has and no others: no plan badge (`plan-badge.tsx`, `planLabel`, `isPro`), progress or achievements, or documentation; "Month in review" opens the fork's `monthly-summary` route (upstream labels it "Monthly summaries"); Admin only with `auth.isAdmin`. Which Settings pages show (billing only with `subscriptionsEnabled`, the full import only with `features.fullImportSettings`) is `settingsVisibility()` in `lib/settings-visibility.ts`, shared with `layouts/settings/layout.tsx`, with `isDemoAccount` where upstream has `isSharedAccount` (the fork has none). Log out calls `clearKey()`, which upstream lost.

## The user menu's Money and Organize groups come from menu-item-provider; Settings keeps preferences and the account
Since upstream #1467 `use-user-menu-model.ts` no longer lists those pages itself: Money is `getMoreNavItems()` and Organize is `getOrganizeNavItems()` (`providers/menu-item-provider.tsx`), so "Month in review" is defined there and the model has no `recurring` row any more (Recurring reaches the sheet through Money). The Account group (Profile, Plan and billing) and Settings' Preferences and Integrations still go through `settingsVisibility()`, and log out still calls `clearKey()`. The Settings side navigation (`layouts/settings/layout.tsx`) lists Appearance, Notifications, Connections, AI Connector, API and the full import, then under Account: User account, Manage Plan and Delete Account (the fork's names until upstream's rename #1464). `/settings` redirects to `/settings/appearance`. Categories, labels and rules left Settings for the hub, and no accounts page lives under Settings any more.
