import { useForecastEditor } from '@/components/forecast/forecast-editor';
import { suggestedTransfer } from '@/components/forecast/forecast-plan-table';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { useFormatAmount } from '@/hooks/use-format-amount';
import { useLocale } from '@/hooks/use-locale';
import {
    accountLabel,
    dayOf,
    listOf,
    monthLongName,
} from '@/lib/forecast/format';
import { cn } from '@/lib/utils';
import { type ForecastData } from '@/types/forecast';
import { __ } from '@/utils/i18n';
import {
    CircleAlertIcon,
    CircleCheckIcon,
    TriangleAlertIcon,
} from 'lucide-react';

interface ForecastAlertsProps {
    forecast: ForecastData;
    onShowMonth: (month: string) => void;
    /** The phone's card: the text stacked over one full-width button. */
    compact?: boolean;
}

function StrongAlert({ forecast, onShowMonth, compact }: ForecastAlertsProps) {
    const locale = useLocale();
    const { formatAmount } = useFormatAmount();
    const { alert, currencyCode } = forecast;

    if (alert.month === null || alert.min === null) {
        return null;
    }

    const month = monthLongName(alert.month, locale);
    const causes = alert.causes.map(
        (cause) =>
            `${cause.name} (${formatAmount(cause.amount, currencyCode, { fractionDigits: 0 })})`,
    );

    return (
        <Alert
            variant="destructive"
            className={cn(
                'flex gap-4 border-destructive/30 bg-destructive/5 px-4 py-4',
                compact
                    ? 'flex-col gap-3 rounded-xl'
                    : 'flex-wrap items-center justify-between',
            )}
            data-test="forecast-alert-strong"
        >
            <div className="flex items-start gap-3">
                <TriangleAlertIcon className="mt-0.5 size-5 shrink-0" />
                <div className="flex flex-col gap-1">
                    <AlertTitle
                        className={cn(
                            'text-sm font-semibold',
                            compact && 'line-clamp-none',
                        )}
                    >
                        {alert.minDate
                            ? __(
                                  'You will drop to :amount around :day :month',
                                  {
                                      amount: formatAmount(
                                          alert.min,
                                          currencyCode,
                                          {
                                              fractionDigits: 0,
                                          },
                                      ),
                                      day: dayOf(alert.minDate),
                                      month,
                                  },
                              )
                            : __('You will drop to :amount in :month', {
                                  amount: formatAmount(
                                      alert.min,
                                      currencyCode,
                                      {
                                          fractionDigits: 0,
                                      },
                                  ),
                                  month,
                              })}
                    </AlertTitle>
                    <AlertDescription>
                        {causes.length > 0
                            ? __(
                                  ':causes land that month. This is what you already know you will pay, not an estimate.',
                                  { causes: listOf(causes, locale) },
                              )
                            : __(
                                  'What you know you will pay and what you usually spend do not fit in the balance that month.',
                              )}
                    </AlertDescription>
                </div>
            </div>
            {compact ? (
                <CompactAction
                    forecast={forecast}
                    onShowMonth={() => onShowMonth(alert.month as string)}
                    label={__('See :month in the plan', { month })}
                />
            ) : (
                <div className="flex flex-wrap gap-2">
                    <Button
                        variant="outline"
                        className="border-destructive/30 bg-background text-destructive hover:text-destructive"
                        onClick={() => onShowMonth(alert.month as string)}
                    >
                        {__('See :month in the plan', { month })}
                    </Button>
                    <PlanTransferButton forecast={forecast} />
                </div>
            )}
        </Alert>
    );
}

/**
 * The phone's single full-width button: the suggested transfer when there is
 * one, else the month the problem is in.
 */
function CompactAction({
    forecast,
    onShowMonth,
    label,
}: {
    forecast: ForecastData;
    onShowMonth: () => void;
    label: string;
}) {
    const editor = useForecastEditor();
    const canTransfer =
        editor !== null &&
        forecast.accounts.some(
            (account) => account.id === forecast.alert.transfer?.fromAccountId,
        );

    if (canTransfer) {
        return (
            <PlanTransferButton
                forecast={forecast}
                className="h-auto min-h-11 w-full whitespace-normal"
            />
        );
    }

    return (
        <Button
            variant="outline"
            className="h-auto min-h-11 w-full border-destructive/30 bg-background whitespace-normal text-destructive hover:text-destructive"
            onClick={onShowMonth}
        >
            {label}
        </Button>
    );
}

/** "Planificar traspaso de 500 € desde Ahorro": the suggested transfer, prefilled. */
function PlanTransferButton({
    forecast,
    className,
}: {
    forecast: ForecastData;
    className?: string;
}) {
    const editor = useForecastEditor();
    const { formatAmount } = useFormatAmount();
    const transfer = forecast.alert.transfer;
    const from = forecast.accounts.find(
        (account) => account.id === transfer?.fromAccountId,
    );

    if (transfer === null || from === undefined || editor === null) {
        return null;
    }

    return (
        <Button
            variant="destructive"
            className={className}
            onClick={() =>
                editor.open(suggestedTransfer(transfer, forecast.account.id))
            }
            data-test="forecast-plan-transfer"
        >
            {__('Plan a transfer of :amount from :account', {
                amount: formatAmount(transfer.amount, forecast.currencyCode, {
                    fractionDigits: 0,
                }),
                account: accountLabel(from.name),
            })}
        </Button>
    );
}

function SoftAlert({ forecast }: { forecast: ForecastData }) {
    const locale = useLocale();
    const months = listOf(
        forecast.alert.softMonths.map((month) => monthLongName(month, locale)),
        locale,
    );

    return (
        <Alert
            variant="warning"
            role="status"
            className="px-4"
            data-test="forecast-alert-soft"
        >
            <CircleAlertIcon />
            <AlertDescription className="text-sm">
                {__(
                    'In :months you are cutting it close: if you spend like in your worst months, the account could go below zero before you get paid.',
                    { months },
                )}
            </AlertDescription>
        </Alert>
    );
}

function AllGood({ forecast }: { forecast: ForecastData }) {
    return (
        <Alert
            role="status"
            className="border-success/30 bg-success/5 px-4 text-success"
            data-test="forecast-alert-ok"
        >
            <CircleCheckIcon />
            <AlertDescription className="text-sm text-success">
                {__(
                    'Your :account holds up for the next :count months, even if you spend like in your worst months.',
                    {
                        account: accountLabel(forecast.account.name),
                        count: forecast.horizon,
                    },
                )}
            </AlertDescription>
        </Alert>
    );
}

/**
 * The warnings above the forecast: a strong problem (the balance falls below
 * zero, or below the wanted minimum), a soft one (only in the worst case), or
 * that the account holds up.
 */
export function ForecastAlerts({
    forecast,
    onShowMonth,
    compact = false,
}: ForecastAlertsProps) {
    const { alert } = forecast;

    return (
        <>
            {alert.level === 'strong' && (
                <StrongAlert
                    forecast={forecast}
                    onShowMonth={onShowMonth}
                    compact={compact}
                />
            )}
            {alert.softMonths.length > 0 && <SoftAlert forecast={forecast} />}
            {alert.level === 'ok' && <AllGood forecast={forecast} />}
        </>
    );
}
