import { Badge } from '@/components/ui/badge';
import { __ } from '@/utils/i18n';

/**
 * The "PRO" badge used to mark paid-plan features across settings.
 */
export function ProBadge({ className }: { className?: string }) {
    return (
        <Badge variant="secondary" className={className}>
            {__('PRO')}
        </Badge>
    );
}
