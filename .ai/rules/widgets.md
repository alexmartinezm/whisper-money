---
paths:
  - 'resources/js/widgets/**'
---

# Widgets

## User widgets run in the app's own page: four layers, none optional
An agent-written widget runs in the app's JavaScript realm, so each layer must hold alone. Validator (validator/): no write rooted at a global or an import, Math/JSON/Intl only as the object of a read, call/apply/bind and DOM members are forbidden names; property access stays a denylist because widget data carries arbitrary API keys. Runtime (runtime/harden-intrinsics.ts, called from registerWidgetModules): freezes the static side of the built-ins, their global bindings and the functions on reachable prototypes, never the prototype objects (override mistake). Registry exports, widget data and element props are frozen. Any change to validator/ or harden-intrinsics.ts needs WidgetRules::VERSION bumped and the hash in WidgetRulesVersionTest updated, so stored widgets are re-checked (WidgetDefinitionService::recheck, widgets:revalidate). Compiled code never leaves the server without that recheck.

## A widget's TransactionList is the app's transactions table, on the host's rows
<TransactionList> is TransactionTable over an in-memory source (custom-dashboards/widget-transaction-table.tsx), handed in through WidgetTransactionTableProvider; the SDK never imports the table, the preview build has no Inertia. The host builds every row from the data IT fetched, looked up by id: the widget only chooses ids, order, limit and the displayRow/badgeOf formatters, and only the user's own categories and labels reach the editable table. Without a host (preview, edit mode, readOnly) the SDK draws read-only rows from transaction-base-columns.tsx, which must not import router or editable cells. Widget rows are the /api/v1 shape: a part of a split is a row with split_parent_id. The rules of transactions-table.md apply to these files too.

## The preview's Inertia stub exports every name the bundled modules import from @inertiajs/react
`vite.widget-preview.config.ts` aliases `@inertiajs/react` to `resources/js/widgets/preview/inertia-page.ts`, which exports `usePage`, `setPreviewPage` and a no-op `router` only. When an app module the preview bundles (SDK components draw app components, which import `lib/` modules) imports another name from Inertia, the preview build fails, and only the second step of `bun run build` (`vite build -c vite.widget-preview.config.ts`) sees it: Pest and vitest do not, so CI's build is the first to fail. Add the name to the stub (inert: the preview has no app to visit) and run `bunx vite build -c vite.widget-preview.config.ts --outDir <a scratch dir>` before pushing.
