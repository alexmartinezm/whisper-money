import { describe } from 'vitest';
import { itClosesModalsOnBackUnderHardenedIntrinsics } from '../testing/modal-back-closes';
import { hardenIntrinsics } from './harden-intrinsics';

// The other order: the intrinsics are hardened first, and the history watch
// is installed afterwards (by the test page helper, before any modal opens).
hardenIntrinsics();

describe('the browser back on a page hardened before it is installed', () => {
    itClosesModalsOnBackUnderHardenedIntrinsics();
});
