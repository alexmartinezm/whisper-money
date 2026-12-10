import {
    destroy,
    store,
} from '@/actions/App/Http/Controllers/Forecast/ForecastTransferController';
import { type ForecastSheetProps } from '@/components/forecast/forecast-editor';
import {
    Field,
    ForecastSheet,
    ImpactCallout,
    Note,
    ScopeChoice,
} from '@/components/forecast/forecast-sheet-parts';
import { AmountInput } from '@/components/ui/amount-input';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { Switch } from '@/components/ui/switch';
import { useForecastSave } from '@/hooks/use-forecast-save';
import { useFormatAmount } from '@/hooks/use-format-amount';
import { useLocale } from '@/hooks/use-locale';
import {
    accountMonths,
    type EstimateScope,
    impactOn,
} from '@/lib/forecast/edits';
import { accountLabel, monthWithYear } from '@/lib/forecast/format';
import {
    type TransferEdit,
    withTransferEdit,
} from '@/lib/forecast/transfer-edits';
import { type ForecastData, type ForecastLine } from '@/types/forecast';
import { __ } from '@/utils/i18n';
import { ArrowDownIcon } from 'lucide-react';
import { useState } from 'react';

interface AccountOption {
    id: string;
    name: string;
}

/**
 * The currency a transfer moves in: its own accounts', which is not the
 * page's when the view shows another account (a transfer only pairs within
 * one currency).
 */
function currencyOf(forecast: ForecastData, own: string[]): string {
    return (
        forecast.accounts.find((account) => own.includes(account.id))
            ?.currencyCode ?? forecast.currencyCode
    );
}

/**
 * The accounts a transfer can be moved to: the ones the forecast covers in
 * the transfer's currency, and its own two, which may be ones it leaves out
 * (a loan the transfer pays).
 */
function accountOptions(
    forecast: ForecastData,
    own: string[],
    currencyCode: string,
): AccountOption[] {
    const covered = forecast.accounts
        .filter((account) => account.currencyCode === currencyCode)
        .map(({ id, name }) => ({ id, name }));
    const others = forecast.accountChoices
        .filter(
            (account) =>
                own.includes(account.id) &&
                !covered.some((option) => option.id === account.id),
        )
        .map(({ id, name }) => ({ id, name }));

    return [...covered, ...others];
}

function AccountSelect({
    id,
    value,
    onChange,
    options,
    disabled,
}: {
    id: string;
    value: string;
    onChange: (value: string) => void;
    options: AccountOption[];
    disabled?: boolean;
}) {
    return (
        <Select value={value} onValueChange={onChange} disabled={disabled}>
            <SelectTrigger id={id} className="w-full">
                <SelectValue />
            </SelectTrigger>
            <SelectContent>
                {options.map((account) => (
                    <SelectItem key={account.id} value={account.id}>
                        {accountLabel(account.name)}
                    </SelectItem>
                ))}
            </SelectContent>
        </Select>
    );
}

/** What the transfer plans for the month now, positive. */
function plannedIn(line: ForecastLine, month: string, current: boolean) {
    return Math.abs(
        current ? (line.current.planned ?? 0) : (line.amounts[month] ?? 0),
    );
}

/**
 * Adjusts one of the usual transfers between the user's accounts, which the
 * forecast learns from their history (fork-only): stops it, sets its figure
 * or moves it to other accounts, for one month or from it on, and puts it
 * back to what the history says. One that follows income has no figure of
 * its own, so it can only be stopped or sent to another account. Only the
 * forecast changes.
 */
export function ForecastTransferSheet({
    forecast,
    projectionInput,
    onClose,
    line,
    month,
}: ForecastSheetProps & { line: ForecastLine; month: string }) {
    const locale = useLocale();
    const { formatAmount } = useFormatAmount();
    const { save, processing, errors } = useForecastSave();
    const visible = forecast.months.map((column) => column.month);
    const transfer = line.transfer ?? {
        fromAccountId: line.definition.accountId,
        toAccountId: line.definition.destinationAccountId ?? '',
        followsIncome: false,
        adjustedMonths: [],
        stoppedMonths: [],
    };
    const from = line.definition.accountId;
    const to = line.definition.destinationAccountId ?? '';
    const wasStopped = transfer.stoppedMonths.includes(month);
    const original = plannedIn(line, month, month === visible[0]);
    const [stopped, setStopped] = useState(wasStopped);
    const [amount, setAmount] = useState(original);
    const [accounts, setAccounts] = useState({ from, to });
    const [scope, setScope] = useState<EstimateScope>('from_here');
    const monthLabel = monthWithYear(month, locale);
    const currencyCode = currencyOf(forecast, [from, to]);
    const options = accountOptions(forecast, [from, to], currencyCode);
    const nameOf = (id: string) =>
        accountLabel(
            forecast.accountChoices.find((account) => account.id === id)
                ?.name ?? '',
        );
    const format = (value: number) =>
        formatAmount(value, currencyCode, { fractionDigits: 0 });

    const moved = accounts.from !== from || accounts.to !== to;
    // Stopped: zero. Resumed with no figure typed: back to the estimate's own. Else the figure, when it changed.
    const resumes =
        wasStopped && !stopped && (transfer.followsIncome || amount === 0);
    const figure = stopped
        ? wasStopped
            ? null
            : 0
        : resumes || transfer.followsIncome || amount === original
          ? null
          : amount;
    const unchanged = figure === null && !resumes && !moved;
    const sameAccount = accounts.from === accounts.to;
    // A field left empty or at zero is not a way to stop a transfer that is running: the switch is.
    const noFigure = figure === 0 && !stopped;
    const invalid = sameAccount || noFigure;
    const edit: TransferEdit = {
        month,
        scope,
        amount: figure,
        accounts: moved ? accounts : null,
    };
    const edited = withTransferEdit(projectionInput, line, edit, visible);
    const impact = resumes
        ? null
        : impactOn(
              forecast.projection,
              accountMonths(edited, forecast.account.id),
          );
    const pair = {
        from_account_id: transfer.fromAccountId,
        to_account_id: transfer.toAccountId,
        month,
    };

    const submit = () =>
        save(
            store(),
            {
                ...pair,
                scope,
                amount: figure,
                estimate: resumes,
                // Only the side that changed: the server keeps the other as it is in force,
                // so a sheet opened before another edit does not undo it.
                new_from_account_id:
                    accounts.from !== from ? accounts.from : null,
                new_to_account_id: accounts.to !== to ? accounts.to : null,
            },
            // What the history gives a resumed transfer is the server's to say.
            resumes
                ? null
                : {
                      input: edited,
                      itemIds: transfer.followsIncome ? [] : [line.id],
                  },
            onClose,
        );

    const backToEstimate = () => save(destroy(), pair, null, onClose);

    return (
        <ForecastSheet
            open
            onOpenChange={(open) => !open && onClose()}
            eyebrow={`${__('Transfer')} · ${accountLabel(forecast.account.name)}`}
            title={`${nameOf(from)} → ${nameOf(to)} · ${monthLabel}`}
            testId="forecast-transfer-sheet"
            footer={
                <>
                    {transfer.adjustedMonths.some(
                        (adjusted) => adjusted >= month,
                    ) ? (
                        <Button
                            variant="ghost"
                            onClick={backToEstimate}
                            disabled={processing}
                            data-test="forecast-transfer-back-to-estimate"
                        >
                            {__('Back to the estimate')}
                        </Button>
                    ) : (
                        <span />
                    )}
                    <div className="flex gap-2">
                        <Button variant="outline" onClick={onClose}>
                            {__('Cancel')}
                        </Button>
                        <Button
                            onClick={submit}
                            disabled={processing || unchanged || invalid}
                        >
                            {__('Save')}
                        </Button>
                    </div>
                </>
            }
        >
            <Card size="sm" className="py-3">
                <CardContent className="flex items-start justify-between gap-4 px-3">
                    <div className="flex flex-col gap-0.5">
                        <Label htmlFor="forecast-transfer-stop">
                            {__('Stop this transfer')}
                        </Label>
                        <span className="text-xs text-muted-foreground">
                            {__(
                                'Nothing moves between these accounts in the months you choose.',
                            )}
                        </span>
                    </div>
                    <Switch
                        id="forecast-transfer-stop"
                        checked={stopped}
                        onCheckedChange={setStopped}
                    />
                </CardContent>
            </Card>

            {transfer.followsIncome ? (
                <Note>
                    {__(
                        'This transfer moves on a share of each income that lands in :account, so it has no amount of its own: you can stop it or change where it goes.',
                        { account: nameOf(from) },
                    )}
                </Note>
            ) : (
                !stopped && (
                    <Field
                        label={__('Amount')}
                        htmlFor="forecast-transfer-amount"
                        hint={
                            wasStopped
                                ? __(
                                      'Leave it at zero to go back to the amount your history gives.',
                                  )
                                : __('Before: :amount', {
                                      amount: format(original),
                                  })
                        }
                        error={
                            errors.amount ??
                            (noFigure
                                ? __('To move nothing, stop the transfer.')
                                : undefined)
                        }
                    >
                        <AmountInput
                            id="forecast-transfer-amount"
                            value={amount}
                            onChange={(value) => setAmount(Math.abs(value))}
                            currencyCode={currencyCode}
                            commitOnChange
                        />
                    </Field>
                )
            )}
            {transfer.followsIncome && errors.amount && (
                <p className="text-sm text-destructive">{errors.amount}</p>
            )}

            <div className="flex flex-col gap-2">
                <Field
                    label={__('From')}
                    htmlFor="forecast-transfer-from"
                    error={errors.new_from_account_id}
                >
                    <AccountSelect
                        id="forecast-transfer-from"
                        value={accounts.from}
                        onChange={(next) =>
                            setAccounts({ ...accounts, from: next })
                        }
                        options={options}
                        disabled={transfer.followsIncome}
                    />
                </Field>
                <ArrowDownIcon
                    aria-hidden="true"
                    className="mx-auto size-5 text-muted-foreground"
                />
                <Field
                    label={__('Towards')}
                    htmlFor="forecast-transfer-to"
                    error={
                        errors.new_to_account_id ??
                        (sameAccount
                            ? __('Choose two different accounts.')
                            : undefined)
                    }
                >
                    <AccountSelect
                        id="forecast-transfer-to"
                        value={accounts.to}
                        onChange={(next) =>
                            setAccounts({ ...accounts, to: next })
                        }
                        options={options}
                    />
                </Field>
            </div>
            {moved && !sameAccount && (
                <Note>
                    {__(
                        'From :month on it moves between these accounts, keeping the day and the amount your history gives it.',
                        { month: monthLabel },
                    )}
                </Note>
            )}

            {figure !== null && (
                <ScopeChoice
                    value={scope}
                    onChange={setScope}
                    options={[
                        {
                            value: 'month',
                            label: __('Only :month', { month: monthLabel }),
                            description: __(
                                'A one-time adjustment. The other months keep their estimate.',
                            ),
                        },
                        {
                            value: 'from_here',
                            label: __(':month onwards', { month: monthLabel }),
                            description: __(
                                'Replaces the estimate from this month on.',
                            ),
                        },
                    ]}
                />
            )}
            {/* The sheet has no field for the pair, the month or the months covered, so their errors show here. */}
            {(
                ['from_account_id', 'to_account_id', 'month', 'scope'] as const
            ).map(
                (field) =>
                    errors[field] && (
                        <p key={field} className="text-sm text-destructive">
                            {errors[field]}
                        </p>
                    ),
            )}

            <Note>
                {__(
                    'This only changes the forecast: nothing is moved between your accounts.',
                )}
            </Note>

            <ImpactCallout
                impact={impact}
                currencyCode={currencyCode}
                threshold={forecast.account.alertThreshold}
                today={forecast.today}
            />
        </ForecastSheet>
    );
}
