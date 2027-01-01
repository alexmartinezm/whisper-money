import { index } from '@/actions/App/Http/Controllers/MonthlySummaryController';
import { PageHeader } from '@/components/page-header';
import { AnalyseMonthButton } from '@/components/summaries/analyse-month-button';
import {
    EmptyState,
    EmptyStateContent,
    EmptyStateDescription,
} from '@/components/ui/empty-state';
import { useLocale } from '@/hooks/use-locale';
import AppLayout from '@/layouts/app-layout';
import { monthLabel } from '@/lib/month-label';
import { type BreadcrumbItem } from '@/types';
import { __ } from '@/utils/i18n';
import { Head } from '@inertiajs/react';

interface Props {
    period: string;
    state: 'ready' | 'open' | 'empty';
}

const breadcrumbs: BreadcrumbItem[] = [
    { title: 'Summaries', href: index().url },
];

function explanation(state: Props['state']): string {
    switch (state) {
        case 'open':
            return __('A month can only be analysed once it has ended.');
        case 'empty':
            return __('There is nothing recorded in that month yet.');
        default:
            return __(
                'This month has not been analysed yet. Nothing is computed until you ask.',
            );
    }
}

export default function MonthlySummaryMonth({ period, state }: Props) {
    const title = monthLabel(period, useLocale());

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title={title} />

            <div className="mx-auto flex w-full max-w-page flex-col gap-6 p-4">
                <PageHeader
                    title={title}
                    description={__(
                        'A reading of one closed month. The figures are frozen the first time you ask, so the month keeps saying the same thing.',
                    )}
                />

                <EmptyState>
                    <EmptyStateDescription>
                        {explanation(state)}
                    </EmptyStateDescription>
                    {state === 'ready' && (
                        <EmptyStateContent>
                            <AnalyseMonthButton period={period} />
                        </EmptyStateContent>
                    )}
                </EmptyState>
            </div>
        </AppLayout>
    );
}
