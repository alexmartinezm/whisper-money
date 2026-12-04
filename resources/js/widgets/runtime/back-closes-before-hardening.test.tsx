import { installBackClosesOverlays } from '@/hooks/use-back-closes';
import { describe } from 'vitest';
import { itClosesModalsOnBackUnderHardenedIntrinsics } from '../testing/modal-back-closes';
import { hardenIntrinsics } from './harden-intrinsics';

// The app's order: app.tsx installs the history watch before Inertia starts,
// and the widget runtime hardens the intrinsics when the first widget loads.
installBackClosesOverlays();
hardenIntrinsics();

describe('the browser back installed before the page is hardened', () => {
    itClosesModalsOnBackUnderHardenedIntrinsics();
});
