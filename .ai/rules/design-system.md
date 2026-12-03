---
paths:
    - 'resources/js/**/*.tsx'
    - 'resources/css/**'
---

# Design system

## Read docs/design-system.md before building or restyling UI

The rules for tokens, primitives, amounts, charts and page patterns live in `docs/design-system.md`; `/design-system` previews the real components. The code (`resources/css/app.css`, `resources/css/theme.css`, `resources/js/components/ui`) is the source of truth. Its debt catalog lists the patterns still in the code that break the rules (raw bordered divs, per-feature stat cards…): don't copy them. Marketing and legal pages (`welcome`, `terms`, `privacy`, `comparison`, `integrations`, `documentation/*`) are out of scope.

## Color policy

- Income amounts in `text-success` with a `+`; expenses in the foreground color with their sign. Never red for an expense.
- Trends: favourable to the user → `success`, unfavourable → `muted-foreground`. Red is never used for trends.
- Warnings → the `warning` token (`text-warning`, `bg-warning text-warning-foreground`). Errors and destructive actions → `destructive` only.
- Charts use only `--chart-1..10` from the user's chart theme; income always takes the same slot; never `--success` in a chart series.
- Tokens, not palette classes: no `text-green-*`, `text-red-*`, `text-emerald-*`, `text-rose-*`, `text-amber-*` in app UI.

## No serif in the app

The app uses IBM Plex Sans (`font-sans`) and Google Sans Code (`font-mono`) only. IBM Plex Serif (`font-marketing-serif`) is for the landing and the documentation diagrams; never use it, `font-serif` or the old `font-heading` in the app (`lib/marketing-serif-guard.test.ts`).

## Reuse components/ui before writing a component

Look in `resources/js/components/ui` (and the feature folders) before writing a new component, and extend a primitive with a variant rather than copying its markup. Money goes through `AmountDisplay`, which handles privacy mode, or `useFormatAmount()` where it must be a string (a translated sentence, an `aria-label`, a chart tick); never `formatCurrency` or `Intl.NumberFormat({ style: 'currency' })` from a component (`lib/amount-display-guard.test.ts`). A bordered group is a `Card`. An app page opens with `PageHeader` (`components/page-header.tsx`: `title`, `description`, `media`, `actions`), its only `<h1>`; `HeadingSmall` is for sections inside a page, never the page title (`lib/page-header-guard.test.ts`). A list, table, chart or page with nothing to show renders `EmptyState` (`components/ui/empty-state.tsx`, `size="inline"` inside a card, cell, drawer or picker), never a hand-rolled centred `<p>` (`lib/empty-state-guard.test.ts`). A label and the figure it names is a `StatTile` (`components/ui/stat-tile.tsx`: `StatTileLabel`, `StatTileValue`, `StatTileTrend`, `StatTileDescription`; `size` `sm`/`md`/`lg`, `variant="muted"`), with the `AmountDisplay` inside `StatTileValue` given no `size` or `weight` so it inherits the tile's (`lib/stat-tile-guard.test.ts`).

## No component branches on the chart theme

A component never reads `chartColorScheme` (or an `isColorful` flag) to choose colors. What a chart slot looks like per theme is decided in CSS (`[data-chart-color=…]` in `app.css`). The branches in `useChartColors` (`hooks/use-chart-color-scheme.tsx`) are known debt, not a pattern to extend.

## Every currency is formatted at a scale of two decimals
The fork stores every currency in hundredths (it never took upstream's #889): `toMajorUnits()`, `formatAmountNumber()` and `formatCompactAmount()` in `resources/js/utils/currency.ts` work at that fixed scale, and `Money::toMinor()` on the server multiplies by 100. Never bring upstream's `currencyDecimals()`, `currencyFactor()` or `setCurrencyDecimals()`: a JPY amount would read a hundred times off.

## Design-system files in a sync: primitives as upstream, lists as the fork
The shared primitives in `resources/js/components/ui` and `components/page-header.tsx` follow upstream byte for byte; a fork-only need goes in the component that uses them. The few that already differ (adaptive-popover, amount-display, amount-input, chart, command, data-table, data-table-view-options, dialog, drawer) carry fork fixes, so upstream's changes are ported onto them by hand. `MARKETING_PAGES` in `lib/source-guard.ts` and the matching list in `eslint.config.js` name only pages the fork has (no `documentation` entries); a guard pattern is never relaxed to let a sync through. `/design-system` sits behind `auth` here (owner decision, 2026-12-03); upstream serves it to everyone.
