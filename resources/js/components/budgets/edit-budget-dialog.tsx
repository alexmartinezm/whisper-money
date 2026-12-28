import { update } from '@/actions/App/Http/Controllers/BudgetController';
import { BudgetExpenseTypeField } from '@/components/budgets/budget-expense-type-field';
import InputError from '@/components/input-error';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { AmountInput } from '@/components/ui/amount-input';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { MultiSelect } from '@/components/ui/multi-select';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import {
    Budget,
    BUDGET_PERIOD_TYPES,
    BudgetExpenseType,
    BudgetPeriod,
    BudgetPeriodType,
    getBudgetPeriodTypeLabel,
    getRolloverTypeLabel,
    periodTypeHasStartDay,
    ROLLOVER_TYPES,
    RolloverType,
} from '@/types/budget';
import { Category } from '@/types/category';
import { isArchivedLabel, Label as LabelType } from '@/types/label';
import { __ } from '@/utils/i18n';
import { router } from '@inertiajs/react';
import { Info } from 'lucide-react';
import { useEffect, useState } from 'react';
import {
    categoryTrackingOptions,
    labelTrackingOptions,
} from './tracking-options';

function idsOf(tracked: { id: string }[] | undefined): string[] {
    return tracked?.map(({ id }) => id) ?? [];
}

function sameIds(left: string[], right: string[]): boolean {
    return (
        left.length === right.length && left.every((id) => right.includes(id))
    );
}

interface Props {
    budget: Budget;
    currentPeriod: Pick<
        BudgetPeriod,
        'allocated_amount' | 'regular_allocated_amount'
    >;
    categories: Category[];
    labels: LabelType[];
    currencyCode?: string;
    open: boolean;
    onOpenChange: (open: boolean) => void;
}

export function EditBudgetDialog({
    budget,
    currentPeriod,
    categories,
    labels,
    currencyCode = 'USD',
    open,
    onOpenChange,
}: Props) {
    const regularAmount =
        currentPeriod.regular_allocated_amount ??
        currentPeriod.allocated_amount;
    const [name, setName] = useState(budget.name);
    const [periodType, setPeriodType] = useState<BudgetPeriodType>(
        budget.period_type as BudgetPeriodType,
    );
    const [periodStartDay, setPeriodStartDay] = useState<number>(
        budget.period_start_day || 1,
    );
    const [allocatedAmount, setAllocatedAmount] =
        useState<number>(regularAmount);
    const [rolloverType, setRolloverType] = useState<RolloverType>(
        budget.rollover_type as RolloverType,
    );
    const [selectedCategoryIds, setSelectedCategoryIds] = useState<string[]>(
        idsOf(budget.categories),
    );
    const [selectedLabelIds, setSelectedLabelIds] = useState<string[]>(
        idsOf(budget.labels),
    );
    const [expenseType, setExpenseType] = useState<BudgetExpenseType>(
        budget.expense_type,
    );
    const [isSubmitting, setIsSubmitting] = useState(false);
    const [errors, setErrors] = useState<Record<string, string>>({});

    useEffect(() => {
        if (open && budget) {
            setName(budget.name);
            setPeriodType(budget.period_type as BudgetPeriodType);
            setPeriodStartDay(budget.period_start_day || 1);
            setAllocatedAmount(regularAmount);
            setRolloverType(budget.rollover_type as RolloverType);
            setSelectedCategoryIds(idsOf(budget.categories));
            setSelectedLabelIds(idsOf(budget.labels));
            setExpenseType(budget.expense_type);
            setErrors({});
        }
    }, [open, budget, regularAmount]);

    // An archived label can't be newly tracked, but one the budget already
    // tracks may stay (the server keeps it) and is removed like any other.
    const trackedLabelIds = new Set(idsOf(budget.labels));
    const trackableLabels = labels.filter(
        (label) => !isArchivedLabel(label) || trackedLabelIds.has(label.id),
    );

    const handleSubmit = (e: React.FormEvent) => {
        e.preventDefault();
        setErrors({});

        if (
            !budget.is_catch_all &&
            selectedCategoryIds.length === 0 &&
            selectedLabelIds.length === 0
        ) {
            setErrors({
                selection: __(
                    'You must select at least one category or label.',
                ),
            });
            return;
        }

        setIsSubmitting(true);

        router.patch(
            update({ budget: budget.id }).url,
            {
                name,
                period_type: periodType,
                period_start_day: periodTypeHasStartDay(periodType)
                    ? periodStartDay
                    : 1,
                // Only what the user changed: the page may show the amount of a
                // past period, or what the budget tracked before another tab's edit.
                ...(allocatedAmount !== regularAmount && {
                    allocated_amount: allocatedAmount,
                }),
                rollover_type: rolloverType,
                ...(!budget.is_catch_all && {
                    ...(!sameIds(
                        selectedCategoryIds,
                        idsOf(budget.categories),
                    ) && {
                        category_ids: selectedCategoryIds,
                    }),
                    ...(!sameIds(selectedLabelIds, idsOf(budget.labels)) && {
                        label_ids: selectedLabelIds,
                    }),
                    expense_type: expenseType,
                }),
            },
            {
                onSuccess: () => {
                    onOpenChange(false);
                },
                onError: (responseErrors) => setErrors(responseErrors),
                onFinish: () => setIsSubmitting(false),
            },
        );
    };

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent className="max-h-[90vh] overflow-y-auto sm:max-w-[600px]">
                <form onSubmit={handleSubmit}>
                    <DialogHeader>
                        <DialogTitle>{__('Edit Budget')}</DialogTitle>
                        <DialogDescription>
                            {__('Update the budget name and what it tracks.')}
                        </DialogDescription>
                    </DialogHeader>

                    <div className="space-y-4 py-4">
                        <Alert>
                            <Info className="h-4 w-4 opacity-50" />
                            <AlertDescription>
                                {__(
                                    'Period and carry-over settings cannot be changed after a budget is created because budgets are calculated historically. If you need different settings, delete this budget and create a new one.',
                                )}
                            </AlertDescription>
                        </Alert>

                        <div className="space-y-2">
                            <Label htmlFor="name">{__('Budget Name')}</Label>
                            <Input
                                id="name"
                                value={name}
                                className="mt-1"
                                onChange={(e) => setName(e.target.value)}
                                placeholder={__('e.g., Monthly Budget')}
                                required
                            />
                        </div>

                        <div className="space-y-2">
                            <Label>{__('Tracking')}</Label>
                            {budget.is_catch_all ? (
                                <>
                                    <div className="flex flex-wrap items-center gap-1">
                                        <Badge variant="secondary">
                                            {__('All untracked expenses')}
                                        </Badge>
                                    </div>
                                    <p className="text-sm text-muted-foreground">
                                        {__(
                                            'This catch-all budget tracks every expense that no other budget covers.',
                                        )}
                                    </p>
                                </>
                            ) : (
                                <>
                                    {errors.selection && (
                                        <div className="rounded-md bg-destructive/10 p-3 text-sm text-destructive">
                                            {errors.selection}
                                        </div>
                                    )}

                                    <div className="space-y-2">
                                        <Label htmlFor="categories">
                                            {__('Categories')}
                                        </Label>
                                        <MultiSelect
                                            id="categories"
                                            options={categoryTrackingOptions(
                                                categories,
                                            )}
                                            selected={selectedCategoryIds}
                                            onChange={setSelectedCategoryIds}
                                            placeholder={__(
                                                'Select categories',
                                            )}
                                            searchPlaceholder={__(
                                                'Search categories…',
                                            )}
                                            emptyText={__(
                                                'No categories found.',
                                            )}
                                        />
                                    </div>

                                    <div className="space-y-2">
                                        <Label htmlFor="labels">
                                            {__('Labels')}
                                        </Label>
                                        <MultiSelect
                                            id="labels"
                                            options={labelTrackingOptions(
                                                trackableLabels,
                                            )}
                                            selected={selectedLabelIds}
                                            onChange={setSelectedLabelIds}
                                            placeholder={__('Select labels')}
                                            searchPlaceholder={__(
                                                'Search labels…',
                                            )}
                                            emptyText={__('No labels found.')}
                                        />
                                        <p className="text-sm text-muted-foreground">
                                            {__(
                                                'Tracking changes recalculate the active period. Closed periods stay unchanged.',
                                            )}
                                        </p>
                                    </div>
                                </>
                            )}
                        </div>

                        {!budget.is_catch_all && (
                            <BudgetExpenseTypeField
                                value={expenseType}
                                onChange={setExpenseType}
                            />
                        )}

                        <div className="space-y-2">
                            <Label htmlFor="period-type">
                                {__('Period Type')}
                            </Label>
                            <div className="mt-1">
                                <Select
                                    value={periodType}
                                    disabled
                                    onValueChange={(value) => {
                                        setPeriodType(
                                            value as BudgetPeriodType,
                                        );
                                        setPeriodStartDay(1);
                                    }}
                                >
                                    <SelectTrigger id="period-type">
                                        <SelectValue />
                                    </SelectTrigger>
                                    <SelectContent>
                                        {BUDGET_PERIOD_TYPES.map((type) => (
                                            <SelectItem key={type} value={type}>
                                                {getBudgetPeriodTypeLabel(type)}
                                            </SelectItem>
                                        ))}
                                    </SelectContent>
                                </Select>
                            </div>
                        </div>

                        {periodTypeHasStartDay(periodType) && (
                            <div className="space-y-2">
                                <Label htmlFor="period-start-day">
                                    {periodType === 'monthly'
                                        ? __('Start Day of Month')
                                        : __('Start Day')}
                                </Label>
                                <Input
                                    id="period-start-day"
                                    disabled
                                    type="number"
                                    className="mt-1"
                                    min={periodType === 'monthly' ? '1' : '0'}
                                    max={periodType === 'monthly' ? '31' : '6'}
                                    value={periodStartDay}
                                    onChange={(e) =>
                                        setPeriodStartDay(
                                            parseInt(e.target.value),
                                        )
                                    }
                                />

                                <p className="text-sm text-muted-foreground">
                                    {periodType === 'monthly'
                                        ? __(
                                              'Day of the month when the period starts (1-31)',
                                          )
                                        : __(
                                              'Day of week (0=Sunday, 6=Saturday)',
                                          )}
                                </p>
                            </div>
                        )}

                        <div className="space-y-2">
                            <Label htmlFor="allocated-amount">
                                {__('Allocated Amount')}
                            </Label>
                            <AmountInput
                                id="allocated-amount"
                                value={allocatedAmount}
                                onChange={setAllocatedAmount}
                                currencyCode={currencyCode}
                                required
                            />
                            <InputError message={errors.allocated_amount} />

                            <p className="text-sm text-muted-foreground">
                                {__(
                                    'This will update the allocated amount for the\n                                current and future periods.',
                                )}
                            </p>
                        </div>

                        <div className="space-y-2">
                            <Label htmlFor="rollover">
                                {__('Rollover Type')}
                            </Label>
                            <div className="mt-1">
                                <Select
                                    disabled
                                    value={rolloverType}
                                    onValueChange={(value) =>
                                        setRolloverType(value as RolloverType)
                                    }
                                >
                                    <SelectTrigger id="rollover">
                                        <SelectValue />
                                    </SelectTrigger>
                                    <SelectContent>
                                        {ROLLOVER_TYPES.map((type) => (
                                            <SelectItem key={type} value={type}>
                                                {getRolloverTypeLabel(type)}
                                            </SelectItem>
                                        ))}
                                    </SelectContent>
                                </Select>
                            </div>
                            <p className="text-sm text-muted-foreground">
                                {rolloverType === 'carry_over'
                                    ? __(
                                          'Unused budget will carry over to the next period.',
                                      )
                                    : __(
                                          'Budget resets to zero at the start of each period.',
                                      )}
                            </p>
                        </div>
                    </div>

                    <DialogFooter>
                        <Button
                            type="button"
                            variant="outline"
                            onClick={() => onOpenChange(false)}
                        >
                            {__('Cancel')}
                        </Button>
                        <Button type="submit" disabled={isSubmitting || !name}>
                            {isSubmitting ? 'Saving...' : 'Save Changes'}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}
