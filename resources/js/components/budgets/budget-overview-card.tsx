import { AmountDisplay } from '@/components/ui/amount-display';
import { EmptyState, EmptyStateDescription } from '@/components/ui/empty-state';
import { Progress } from '@/components/ui/progress';
import type {
    BudgetStatus,
    BudgetSummary,
    BudgetSummaryGroup,
} from '@/types/budget';
import { __ } from '@/utils/i18n';
import { CheckCircle2 } from 'lucide-react';

interface Props {
    budgetSummary: BudgetSummary;
    currencyCode: string;
}

function statusClass(status: BudgetStatus): string {
    if (status === 'over_limit') return 'text-warning';
    if (status === 'close_to_limit') {
        return 'text-warning/70';
    }
    return 'text-success';
}

function progressIndicatorClass(status: BudgetStatus): string {
    if (status === 'over_limit') return 'bg-warning';
    if (status === 'close_to_limit') {
        return 'bg-warning/70';
    }
    return 'bg-success';
}

/**
 * A one-line remaining figure for budgets on a longer period than the
 * monthly hero, which stays out of the hero's totals.
 */
function LongPeriodRemainingLine({
    summary,
    currencyCode,
    testId,
    remainingLabel,
    exceededLabel,
}: {
    summary: BudgetSummaryGroup;
    currencyCode: string;
    testId: string;
    remainingLabel: string;
    exceededLabel: string;
}) {
    const isOverLimit = summary.total_remaining < 0;

    return (
        <p
            data-testid={testId}
            className={`text-sm ${
                isOverLimit
                    ? statusClass(summary.status)
                    : 'text-muted-foreground'
            }`}
        >
            <span className="font-medium">
                {isOverLimit ? exceededLabel : remainingLabel}
            </span>{' '}
            <AmountDisplay
                amountInCents={Math.abs(summary.total_remaining)}
                currencyCode={currencyCode}
                weight="semibold"
            />
        </p>
    );
}

export function BudgetOverviewCard({ budgetSummary, currencyCode }: Props) {
    const monthlySummary = budgetSummary.groups.find(
        (group) => group.period_type === 'monthly',
    );
    const quarterlySummary = budgetSummary.groups.find(
        (group) => group.period_type === 'quarterly',
    );
    const yearlySummary = budgetSummary.groups.find(
        (group) => group.period_type === 'yearly',
    );
    const attentionSummary = monthlySummary
        ? [
              monthlySummary.over_limit_count > 0 &&
                  `${monthlySummary.over_limit_count} ${__('over limit')}`,
              monthlySummary.close_to_limit_count > 0 &&
                  `${monthlySummary.close_to_limit_count} ${__('close to limit')}`,
          ]
              .filter(Boolean)
              .join(' · ')
        : '';

    return (
        <section className="space-y-5" aria-labelledby="budget-overview-title">
            <div className="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
                <div>
                    <h2
                        id="budget-overview-title"
                        className="text-base font-semibold"
                    >
                        {__('Monthly budget overview')}
                    </h2>
                    <p className="text-sm text-muted-foreground">
                        {__(
                            'Active monthly budget totals for the current period',
                        )}
                    </p>
                </div>
                {monthlySummary && (
                    <div
                        className="flex items-center gap-2 text-sm"
                        aria-label={__('Budget status')}
                        aria-live="polite"
                    >
                        {attentionSummary ? (
                            <span
                                className={statusClass(monthlySummary.status)}
                            >
                                {attentionSummary}
                            </span>
                        ) : (
                            <span className="flex items-center gap-1 text-success">
                                <CheckCircle2 className="h-4 w-4" />
                                {__('On track')}
                            </span>
                        )}
                    </div>
                )}
            </div>

            {monthlySummary ? (
                <div
                    data-testid="budget-overview-hero"
                    data-status={monthlySummary.status}
                    className="rounded-xl bg-muted/50 p-4 sm:p-5"
                >
                    <div className="flex flex-col gap-1 sm:flex-row sm:items-end sm:justify-between sm:gap-4">
                        <div>
                            <p
                                className={`text-sm font-medium ${statusClass(monthlySummary.status)}`}
                            >
                                {monthlySummary.status === 'over_limit'
                                    ? __('Monthly over budget')
                                    : __('Monthly remaining')}
                            </p>
                            <p
                                className={`mt-1 text-2xl font-semibold tabular-nums ${statusClass(monthlySummary.status)}`}
                            >
                                <AmountDisplay
                                    amountInCents={
                                        monthlySummary.total_remaining
                                    }
                                    currencyCode={currencyCode}
                                    weight="semibold"
                                />
                            </p>
                        </div>
                        <div className="text-sm text-muted-foreground sm:text-right">
                            <p>{__('Consumed in monthly budgets')}</p>
                            <p className="font-medium text-foreground">
                                <AmountDisplay
                                    amountInCents={monthlySummary.total_spent}
                                    currencyCode={currencyCode}
                                    weight="semibold"
                                />{' '}
                                {__('of')}{' '}
                                <AmountDisplay
                                    amountInCents={
                                        monthlySummary.total_available
                                    }
                                    currencyCode={currencyCode}
                                />
                            </p>
                        </div>
                    </div>
                    {monthlySummary.total_carried_over !== 0 && (
                        <p className="mt-2 text-xs text-muted-foreground">
                            +{' '}
                            <AmountDisplay
                                amountInCents={
                                    monthlySummary.total_carried_over
                                }
                                currencyCode={currencyCode}
                            />{' '}
                            {__('carried over')}
                        </p>
                    )}
                    <Progress
                        value={Math.min(
                            Math.max(monthlySummary.percentage_used, 0),
                            100,
                        )}
                        className="mt-4 h-2"
                        indicatorClassName={progressIndicatorClass(
                            monthlySummary.status,
                        )}
                        aria-label={__('Overall monthly budget progress')}
                        aria-valuetext={`${monthlySummary.percentage_used.toFixed(1)}%`}
                        data-status={monthlySummary.status}
                    />
                </div>
            ) : (
                <EmptyState
                    size="inline"
                    data-testid="budget-overview-monthly-empty"
                    className="rounded-xl bg-muted/50 p-4 sm:p-5"
                >
                    <EmptyStateDescription>
                        {__('No active monthly budgets')}
                    </EmptyStateDescription>
                </EmptyState>
            )}

            {(quarterlySummary || yearlySummary) && (
                <div className="flex flex-col gap-1">
                    {quarterlySummary && (
                        <LongPeriodRemainingLine
                            summary={quarterlySummary}
                            currencyCode={currencyCode}
                            testId="budget-overview-quarterly"
                            remainingLabel={__('Quarterly remaining')}
                            exceededLabel={__('Quarterly budget exceeded by')}
                        />
                    )}
                    {yearlySummary && (
                        <LongPeriodRemainingLine
                            summary={yearlySummary}
                            currencyCode={currencyCode}
                            testId="budget-overview-yearly"
                            remainingLabel={__('Yearly remaining')}
                            exceededLabel={__('Yearly budget exceeded by')}
                        />
                    )}
                </div>
            )}
        </section>
    );
}
