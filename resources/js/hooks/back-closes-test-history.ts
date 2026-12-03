import { type Mock, vi } from 'vitest';
import {
    installBackClosesOverlays,
    resetBackClosesForTests,
} from './use-back-closes';

/**
 * A history to press back on in a component's test: the overlays' listener
 * first, as app.tsx installs it, then `page`, standing in for Inertia's,
 * which would leave or remount the page. It first lets the pops of dialogs
 * other tests left open land (they give their entries back as they unmount),
 * so the test starts from a clean history.
 */
export async function backClosesTestHistory(): Promise<{
    page: Mock;
    stop: () => void;
}> {
    await new Promise((resolve) => setTimeout(resolve, 20));
    resetBackClosesForTests();
    installBackClosesOverlays();
    window.history.replaceState({ page: 'transactions' }, '', '/start');

    const page = vi.fn();
    window.addEventListener('popstate', page);

    return {
        page,
        stop: () => {
            window.removeEventListener('popstate', page);
            resetBackClosesForTests();
        },
    };
}
