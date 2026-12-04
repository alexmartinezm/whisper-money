import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogTitle,
    DialogTrigger,
} from '@/components/ui/dialog';
import { listenAsThePage } from '@/hooks/back-closes-test-page';
import {
    act,
    fireEvent,
    render,
    screen,
    waitFor,
} from '@testing-library/react';
import { useState } from 'react';
import { beforeEach, expect, it, vi } from 'vitest';

function settle() {
    return act(() => new Promise((resolve) => setTimeout(resolve, 20)));
}

function back() {
    act(() => window.history.back());
}

function UncontrolledDialog() {
    return (
        <Dialog>
            <DialogTrigger>Open</DialogTrigger>
            <DialogContent>
                <DialogTitle>Edit</DialogTitle>
                <DialogDescription>An uncontrolled dialog</DialogDescription>
            </DialogContent>
        </Dialog>
    );
}

function ClosableDialog() {
    const [open, setOpen] = useState(true);

    return (
        <Dialog open={open} onOpenChange={setOpen}>
            <DialogContent showCloseButton={false}>
                <DialogTitle>Edit</DialogTitle>
                <DialogDescription>A dialog with a button</DialogDescription>
                <button type="button" onClick={() => setOpen(false)}>
                    Done
                </button>
            </DialogContent>
        </Dialog>
    );
}

/**
 * What the app's modals do with the browser's back on a page where the widget
 * runtime has hardened the intrinsics (runtime/harden-intrinsics.ts), for a
 * test file that sets up the order of the two first.
 */
export function itClosesModalsOnBackUnderHardenedIntrinsics(): void {
    const pageListener = listenAsThePage();

    beforeEach(() => {
        // A page to go back to.
        window.history.replaceState({ page: 'dashboard' }, '', '/dashboard');
        window.history.pushState({ page: 'transactions' }, '', '/start');
    });

    it('runs on a hardened page that keeps the history writable', () => {
        expect(Object.isFrozen(Math)).toBe(true);
        expect(Object.isFrozen(Function.prototype.apply)).toBe(true);
        expect(Object.isFrozen(History.prototype)).toBe(false);
        expect(Object.isFrozen(window.history)).toBe(false);
    });

    it('gives a modal its history entry, and back closes it on the page', async () => {
        const pushes = vi.spyOn(History.prototype, 'pushState');
        render(<UncontrolledDialog />);

        fireEvent.click(screen.getByRole('button', { name: 'Open' }));

        expect(screen.getByRole('dialog')).toBeInTheDocument();
        expect(pushes).toHaveBeenCalledOnce();

        back();

        await waitFor(() =>
            expect(screen.queryByRole('dialog')).not.toBeInTheDocument(),
        );
        expect(pageListener).not.toHaveBeenCalled();
        expect(window.location.pathname).toBe('/start');
    });

    it('gives the entry back when the modal closes from its own button', async () => {
        const go = vi.spyOn(window.history, 'go');
        render(<ClosableDialog />);

        fireEvent.click(screen.getByRole('button', { name: 'Done' }));
        await settle();

        expect(go).toHaveBeenCalledOnce();
        expect(go).toHaveBeenCalledWith(-1);

        back();

        await waitFor(() => expect(pageListener).toHaveBeenCalledOnce());
    });

    it('keeps a visit made under an open modal, with the page it opened on behind it', async () => {
        render(<ClosableDialog />);

        // What Inertia's visit does: write the new page through history.
        act(() =>
            window.history.pushState({ page: 'budgets' }, '', '/budgets'),
        );
        await settle();

        expect(window.location.pathname).toBe('/budgets');

        back();

        await waitFor(() => expect(pageListener).toHaveBeenCalledOnce());
        expect(window.location.pathname).toBe('/start');
    });
}
