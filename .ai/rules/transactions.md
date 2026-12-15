---
paths:
  - 'resources/js/{app.tsx,hooks/use-back-closes.ts,hooks/back-closes-test-page.ts,components/shortcuts/shortcut-layer.tsx,components/transactions/edit-transaction-dialog.tsx,components/transactions/split-transaction-dialog.tsx,components/transactions/recurring-charges-panel.tsx}'
---

# Transactions

## Since upstream #1480 no modal calls useBackCloses for itself
`ShortcutLayerRoot` now gives every Dialog, AlertDialog, Sheet and Drawer its history entry (see "The browser's back closes every modal" in js.md), so the transaction dialog, the recurring charges panel and the split dialog no longer call `useBackCloses` for their own open state: a root that does pushes two entries. The only calls left are for a view inside a modal (the recurring charge detail, the user menu sheet's levels). `hooks/back-closes-test-history.ts` is gone: a test of a modal and the back button uses `listenAsThePage()` from `hooks/back-closes-test-page.ts` and lets the pops of modals an earlier test left open land first. `use-back-closes.ts`, `components/shortcuts/shortcut-layer.tsx` and `back-closes-test-page.ts` stay byte for byte upstream's, and `installBackClosesOverlays()` still runs in `app.tsx` before `createInertiaApp`, so its popstate listener is registered ahead of Inertia's. A modal that opens from its URL and navigates when it closes makes that visit with `replace: true` (the integration requests drawer in `pages/dashboard.tsx`): a pushed visit leaves the opening URL under the new page, and back reopens the modal for ever. Limit left: a same-URL reload under an open modal leaves the entry beneath with stale props.
