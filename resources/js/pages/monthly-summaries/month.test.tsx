import { fireEvent, render, screen } from '@testing-library/react';
import { toast } from 'sonner';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import MonthlySummaryMonth from './month';

const { post } = vi.hoisted(() => ({ post: vi.fn() }));

vi.mock('@inertiajs/react', () => ({
    Head: () => null,
    router: { post },
    usePage: () => ({ props: { locale: 'en' } }),
}));
vi.mock('sonner', () => ({ toast: { error: vi.fn(), success: vi.fn() } }));
vi.mock('@/layouts/app-layout', () => ({
    default: ({ children }: { children: React.ReactNode }) => <>{children}</>,
}));

describe('MonthlySummaryMonth', () => {
    beforeEach(() => vi.clearAllMocks());

    it('asks for the month on show, and only when pressed', () => {
        render(<MonthlySummaryMonth period="2026-12" state="ready" />);
        expect(
            screen.getByRole('heading', { name: 'December 2026' }),
        ).toBeInTheDocument();
        expect(post).not.toHaveBeenCalled();

        fireEvent.click(
            screen.getByRole('button', { name: 'Analyse this month' }),
        );

        expect(post).toHaveBeenCalledWith(
            '/monthly-summary',
            { period: '2026-12' },
            expect.anything(),
        );
        expect(screen.getByRole('button')).toBeDisabled();
    });

    it('says why a month could not be worked out', () => {
        render(<MonthlySummaryMonth period="2026-12" state="ready" />);
        fireEvent.click(screen.getByRole('button'));

        post.mock.calls[0][2].onSuccess({
            props: { flash: { error: 'Nothing recorded.' } },
        });

        expect(toast.error).toHaveBeenCalledWith('Nothing recorded.');
    });

    it.each([
        ['open', 'A month can only be analysed once it has ended.'],
        ['empty', 'There is nothing recorded in that month yet.'],
    ] as const)('offers nothing for a month that is %s', (state, text) => {
        render(<MonthlySummaryMonth period="2027-01" state={state} />);

        expect(screen.getByText(text)).toBeInTheDocument();
        expect(screen.queryByRole('button')).toBeNull();
    });
});
