import { store } from '@/actions/App/Http/Controllers/MonthlySummaryController';
import { toastFlash } from '@/components/admin/newsletters/toast-flash';
import { Button } from '@/components/ui/button';
import { __ } from '@/utils/i18n';
import { router } from '@inertiajs/react';
import { useState } from 'react';
import { toast } from 'sonner';

export function AnalyseMonthButton({ period }: { period: string }) {
    const [working, setWorking] = useState(false);

    return (
        <Button
            disabled={working}
            onClick={() => {
                setWorking(true);
                router.post(
                    store().url,
                    { period },
                    {
                        onSuccess: toastFlash,
                        onError: (errors) => toast.error(errors.period),
                        onFinish: () => setWorking(false),
                    },
                );
            }}
        >
            {__('Analyse this month')}
        </Button>
    );
}
