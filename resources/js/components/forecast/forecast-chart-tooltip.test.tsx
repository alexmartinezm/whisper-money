import { allForecast } from '@/pages/forecast/forecast.fixture';
import { render } from '@testing-library/react';
import { describe, expect, it, vi } from 'vitest';
import { ForecastChartTooltip } from './forecast-chart-tooltip';

vi.mock('@/hooks/use-locale', () => ({ useLocale: () => 'en' }));

vi.mock('@/components/ui/amount-display', () => ({
    AmountDisplay: ({ amountInCents }: { amountInCents: number }) => (
        <span>{amountInCents}</span>
    ),
}));

const COLORS = { income: 'a', expenses: 'b', close: 'c' };

describe('the forecast chart tooltip (sync adaptation)', () => {
    it('labels an account still encrypted on the device among the ones that run short', () => {
        const base = allForecast();
        const forecast = allForecast({
            accountForecasts: [
                { ...base.accountForecasts[0], name: '' },
                base.accountForecasts[1],
            ],
        });

        render(
            <ForecastChartTooltip
                active
                label="2027-04"
                coordinate={{ x: 0, y: 0 }}
                points={[
                    {
                        month: '2027-04',
                        status: 'future',
                        income: 300000,
                        expenses: 200000,
                        close: 100000,
                        band: [90000, 110000],
                        min: null,
                    },
                ]}
                forecast={forecast}
                colors={COLORS}
            />,
        );

        const tooltip = document.querySelector(
            '[data-test="forecast-chart-tooltip"]',
        );
        expect(tooltip).toHaveTextContent('Accounts with a warning');
        expect(tooltip).toHaveTextContent('Encrypted account');
    });
});
