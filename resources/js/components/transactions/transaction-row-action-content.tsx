import { useFormatSharePercentage } from '@/hooks/use-format-share-percentage';
import { type TransactionRowAction } from '@/lib/transaction-row-actions';

function ActionPercentage({ percentage }: { percentage: number }) {
    const formatShare = useFormatSharePercentage();

    return (
        <span className="ml-auto pl-2 font-mono text-xs text-muted-foreground">
            {formatShare(percentage)}
        </span>
    );
}

/**
 * What a row action's menu item reads, the same in the dropdown and the
 * right-click menu: its icon, its label and, muted at the end, a percentage.
 */
export function TransactionRowActionContent({
    action,
}: {
    action: TransactionRowAction;
}) {
    const Icon = action.icon;

    return (
        <>
            {Icon && <Icon aria-hidden />}
            <span className="flex-1">{action.label}</span>
            {action.percentage !== undefined && (
                <ActionPercentage percentage={action.percentage} />
            )}
        </>
    );
}
