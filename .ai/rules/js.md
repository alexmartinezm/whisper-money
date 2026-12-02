---
paths:
  - 'resources/js/**'
---

# Js

## Keyboard shortcuts go through the shortcut system, never an ad-hoc keydown listener
Declare the shortcut in SHORTCUTS (resources/js/lib/shortcut-catalog.ts: keys like `mod+enter`, scope, translated description), handle it with useShortcut(id, handler, { enabled }) or <Shortcut>, and show it with <ShortcutKbd id> plus the hint's aria-keyshortcuts, so the chip reads the same entry the handler does. Never add a window/document keydown listener for a shortcut: the registry owns the only one, and the catalog test rejects two shortcuts on the same keys in overlapping scopes and combos the browser keeps (mod+N/T/W/R/L/Q/P, copy/paste…). The listeners in the sidebar (⌘B) and the categorize page/onboarding step (Ctrl+R/N/B) predate the system and are pending migration.

## A dialog registers its shortcuts from inside DialogContent
The content of Dialog, AlertDialog, Sheet and Drawer is a modal shortcut layer: while open it sits on top of the stack and the layers beneath, the page included, get no keys except `global`-scope shortcuts. useShortcut registers on the layer of the component that calls it, found through React context, so a component that renders its own <Dialog> must place <Shortcut id onTrigger enabled /> inside <DialogContent>; called in the component body, the shortcut lands on the page's layer and sleeps while the dialog is open. The four roots render through ShortcutLayerRoot, which mirrors their open state so a closing modal's shortcuts stop at once (Radix and vaul keep the content mounted through the exit animation, and a second ⌘⏎ there would save twice). A new modal primitive needs both: ShortcutLayerRoot around its root, ShortcutLayer inside its content.

## Shortcut keys: bubble phase, defaultPrevented wins, platform text only after hydration
The registry listens on window in the bubble phase and skips events already defaultPrevented, so a widget that owns a key keeps it: cmdk's Enter, Radix Select's typeahead, Radix's Escape. A guard that must run before Radix (sortable-grid's capture-phase Escape) cannot be a registry shortcut. Plain-key shortcuts never fire from text fields or comboboxes (a closed Radix Select trigger still picks options by typeahead); modifier shortcuts opt in with allowInEditable. Nothing fires from inside an open listbox or menu, so ⌘⏎ never saves under a picker that is still choosing. ⌘ vs Ctrl is unknown on the server (SSR): read it through usePlatform/useShortcutHint, which return null until hydrated, never from navigator during render.

## The drawer body of PopoverOrDrawer stops touchmove propagation: don't remove it
In adaptive-popover.tsx the drawer branch's body has onTouchMove={keepTouchMoveFromScrollLock} and overscroll-contain (on the body and, via DRAWER_COMMAND_CLASS, on the cmdk list). The modal drawer's scroll lock (react-remove-scroll, a touchmove listener on document) cancels the first touchmove of a tap whose finger slides down while the list is at its top, and iOS WebKit then drops the click: the row highlights but onSelect never runs. Stopping the event in React keeps it from bubbling past the portal to document; overscroll-contain keeps the page behind from scrolling. Only reproducible on iOS (simulator or device), not in headless Chromium.

## Drawer turns vaul's iOS usePreventScroll off by default: don't remove it
The Drawer wrapper in components/ui/drawer.tsx passes disablePreventScroll={false} to vaul's Root, before {...props} so a caller can override it. The name is inverted: vaul defaults it to true, and false is what turns the hook off. With the hook on, iOS scrolls the page to the top when the drawer opens and restores the scroll mid-touch as soon as a drag starts; vaul measures the drag with event.pageY, so with the page scrolled down a tap whose finger moves a few px reads as a long swipe and closes the drawer instead of clicking (a picker's option is never applied). Radix's RemoveScroll still locks the page behind. This is a different case from the touchmove fix above; keep both. Only reproducible on iOS (simulator or device).
