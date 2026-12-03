---
paths:
  - 'resources/js/{app.tsx,hooks/use-back-closes.ts,hooks/back-closes-test-history.ts,components/transactions/edit-transaction-dialog.tsx,components/transactions/split-transaction-dialog.tsx,components/transactions/recurring-charges-panel.tsx}'
---

# Transactions

## The browser's back closes overlays for every user, through use-back-closes
Upstream #1462, no flag. `installBackClosesOverlays()` runs in `app.tsx` before `createInertiaApp`, because its popstate listener must be registered ahead of Inertia's. An overlay calling `useBackCloses(open, onClose)` pushes a copy of the current history entry when it opens and gives it back when it closes any other way; back closes the top overlay and Inertia never sees the event. It is used by the transaction dialog, the recurring charges panel and its detail, and the split dialog (fork adaptation: it opens as the transaction dialog closes, and back used to leave the page with the parts typed). A dialog holding typed input that opens from one of these uses the hook too. The hook file stays byte for byte upstream's. Known limits until upstream #1480 is taken, which reworks it for every dialog, sheet and drawer: a visit to another URL under an open overlay leaves a ghost entry (the Transactions search debounce can do it), a same-URL reload under an open overlay leaves the entry beneath with stale props, and the other dialogs and drawers still leave the page on back. When #1480 comes, drop the line added to `split-transaction-dialog.tsx` and merge `hooks/back-closes-test-history.ts` into its test helper.
