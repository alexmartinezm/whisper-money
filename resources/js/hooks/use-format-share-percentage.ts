import { useFormatAmount } from '@/hooks/use-format-amount';
import { useLocale } from '@/hooks/use-locale';
import { formatSharePercentage } from '@/lib/transaction-share';

/**
 * A row's share as the reader's locale writes it, masked in privacy mode like
 * the amounts it sits next to: the share says how much of the movement is the
 * user's, which the masked amounts would otherwise give away.
 */
export function useFormatSharePercentage(): (percentage: number) => string {
    const locale = useLocale();
    const { maskAmount } = useFormatAmount();

    return (percentage) =>
        maskAmount(formatSharePercentage(percentage, locale));
}
