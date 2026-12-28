import { updatePeriod } from '@/actions/App/Http/Controllers/BudgetController';
import InputError from '@/components/input-error';
import { AmountInput } from '@/components/ui/amount-input';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import { Label } from '@/components/ui/label';
import { __ } from '@/utils/i18n';
import { router } from '@inertiajs/react';
import { type FormEvent, useEffect, useState } from 'react';

interface PlanningPeriodAllocationProps {
    budgetId: string;
    periodId: string;
    allocatedAmount: number;
    currencyCode: string;
}

export function PlanningPeriodAllocation({
    budgetId,
    periodId,
    allocatedAmount,
    currencyCode,
}: PlanningPeriodAllocationProps) {
    const [allocation, setAllocation] = useState(allocatedAmount);
    const [isSaving, setIsSaving] = useState(false);
    const [error, setError] = useState<string>();

    useEffect(() => {
        setAllocation(allocatedAmount);
    }, [allocatedAmount, periodId]);

    const handleSubmit = (event: FormEvent<HTMLFormElement>) => {
        event.preventDefault();
        setIsSaving(true);
        setError(undefined);
        router.patch(
            updatePeriod({ budget: budgetId, period: periodId }).url,
            { allocated_amount: allocation },
            {
                onError: (errors) => setError(errors.allocated_amount),
                onFinish: () => setIsSaving(false),
            },
        );
    };

    return (
        <form aria-label={__('Planning allocation')} onSubmit={handleSubmit}>
            <Card size="sm">
                <CardContent className="flex flex-col gap-3 sm:flex-row sm:items-end">
                    <div className="flex-1 space-y-2">
                        <Label htmlFor="planning-allocated-amount">
                            {__('Allocated Amount')}
                        </Label>
                        <AmountInput
                            id="planning-allocated-amount"
                            value={allocation}
                            onChange={setAllocation}
                            commitOnChange
                            currencyCode={currencyCode}
                            required
                        />
                        <InputError message={error} />
                    </div>
                    <Button type="submit" disabled={isSaving}>
                        {isSaving ? __('Saving...') : __('Save allocation')}
                    </Button>
                </CardContent>
            </Card>
        </form>
    );
}
