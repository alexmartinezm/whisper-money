import { FixedPrivacyMode } from '@/contexts/privacy-mode-context';
import { render } from '@testing-library/react';
import { Users } from 'lucide-react';
import { describe, expect, it, vi } from 'vitest';
import { TransactionRowActionContent } from './transaction-row-action-content';

vi.mock('@/hooks/use-locale', () => ({
    useLocale: () => 'en-US',
}));

const shareAction = {
    id: 'share',
    label: 'My share…',
    onSelect: vi.fn(),
    icon: Users,
    percentage: 25,
};

function renderAction(privacy: boolean) {
    return render(
        <FixedPrivacyMode enabled={privacy}>
            <TransactionRowActionContent action={shareAction} />
        </FixedPrivacyMode>,
    );
}

describe('TransactionRowActionContent', () => {
    it("shows the row's share after the label", () => {
        const { container } = renderAction(false);

        expect(container.textContent).toBe('My share…25%');
    });

    it('masks the share in privacy mode', () => {
        const { container } = renderAction(true);

        expect(container.textContent).toContain('My share…');
        expect(container.textContent).not.toMatch(/\d/);
    });
});
