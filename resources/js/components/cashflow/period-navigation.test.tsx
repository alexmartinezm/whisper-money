import { setTranslations } from '@/utils/i18n';
import { fireEvent, render, screen } from '@testing-library/react';
import { isSameDay } from 'date-fns';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { PeriodNavigation } from './period-navigation';

vi.mock('@inertiajs/react', () => ({
    usePage: () => ({ props: { locale: 'es' } }),
}));

describe('PeriodNavigation', () => {
    afterEach(() => {
        setTranslations({});
        vi.useRealTimers();
    });

    it('translates period type labels at render time', () => {
        setTranslations({
            Month: 'Mes',
            Quarter: 'Trimestre',
            Year: 'Año',
        });

        render(
            <PeriodNavigation
                currentDate={new Date(2026, 0, 1)}
                periodType="month"
                onDateChange={() => undefined}
                onPeriodTypeChange={() => undefined}
            />,
        );

        expect(screen.getByRole('button', { name: 'Mes' })).toBeInTheDocument();
        expect(
            screen.getByRole('button', { name: 'Trimestre' }),
        ).toBeInTheDocument();
        expect(screen.getByRole('button', { name: 'Año' })).toBeInTheDocument();
    });

    describe("the owner's today against the browser's", () => {
        /** The browser's clock, a day away from the owner's in these tests. */
        function browserClockAt(date: Date) {
            vi.useFakeTimers({ toFake: ['Date'] });
            vi.setSystemTime(date);
        }

        function renderMonth(
            currentDate: Date,
            today?: Date,
        ): ReturnType<typeof vi.fn> {
            const onDateChange = vi.fn();

            render(
                <PeriodNavigation
                    currentDate={currentDate}
                    periodType="month"
                    onDateChange={onDateChange}
                    onPeriodTypeChange={() => undefined}
                    today={today}
                />,
            );

            return onDateChange;
        }

        function nextButton(): HTMLButtonElement {
            return screen.getByRole<HTMLButtonElement>('button', {
                name: 'Next period',
            });
        }

        it("stops at the owner's month while the browser is already in the next one", () => {
            // Los Angeles still on 30 Nov, the browser already on 1 Dec.
            browserClockAt(new Date(2026, 11, 1, 9));
            renderMonth(new Date(2026, 10, 1), new Date(2026, 10, 30));

            expect(nextButton().disabled).toBe(true);
        });

        it('lets the owner step into their month while the browser is still in the one before', () => {
            // Auckland already on 1 Dec, the browser still on 30 Nov.
            browserClockAt(new Date(2026, 10, 30, 20));
            renderMonth(new Date(2026, 10, 1), new Date(2026, 11, 1));

            expect(nextButton().disabled).toBe(false);
        });

        it("sends the label to the owner's current period", () => {
            browserClockAt(new Date(2026, 10, 30, 20));
            const ownerToday = new Date(2026, 11, 1);
            const onDateChange = renderMonth(new Date(2026, 8, 1), ownerToday);

            fireEvent.click(screen.getByRole('button', { name: /2026/ }));

            expect(onDateChange).toHaveBeenCalledTimes(1);
            expect(
                isSameDay(onDateChange.mock.calls[0][0] as Date, ownerToday),
            ).toBe(true);
        });

        it("caps a custom range at the owner's today", () => {
            // Los Angeles still on 30 Nov, the browser already on 1 Dec.
            browserClockAt(new Date(2026, 11, 1, 9));

            render(
                <PeriodNavigation
                    currentDate={new Date(2026, 10, 1)}
                    periodType="custom"
                    onDateChange={() => undefined}
                    onPeriodTypeChange={() => undefined}
                    customRange={{
                        from: new Date(2026, 10, 1),
                        to: new Date(2026, 10, 30),
                    }}
                    onCustomRangeChange={() => undefined}
                    today={new Date(2026, 10, 30)}
                />,
            );

            expect(nextButton().disabled).toBe(true);
        });

        it("keeps the browser's today when no owner's today is given", () => {
            browserClockAt(new Date(2026, 11, 1, 9));
            const onDateChange = renderMonth(new Date(2026, 10, 1));

            expect(nextButton().disabled).toBe(false);

            fireEvent.click(screen.getByRole('button', { name: /2026/ }));

            expect(
                isSameDay(
                    onDateChange.mock.calls[0][0] as Date,
                    new Date(2026, 11, 1),
                ),
            ).toBe(true);
        });
    });
});
