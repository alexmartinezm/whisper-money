import { describe } from 'vitest';
import { itClosesModalsOnBackUnderHardenedIntrinsics } from '../testing/modal-back-closes';
import { hardenIntrinsics } from './harden-intrinsics';

// A page with no app.tsx (a widget preview): the intrinsics are hardened
// first, and the first modal installs the history watch as it opens.
hardenIntrinsics();

describe('the browser back on a page hardened before it is installed', () => {
    itClosesModalsOnBackUnderHardenedIntrinsics();
});
