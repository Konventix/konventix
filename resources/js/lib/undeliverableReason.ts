import { trans } from 'laravel-vue-i18n';

/**
 * Why an address is marked as no longer receiving mail (#529); the stored
 * code stays the fallback for a reason added later.
 */
export function undeliverableReasonLabel(reason: string | null): string {
    const labels: Record<string, string> = {
        hard_bounce: trans('Hard bounce'),
        operator: trans('Marked by an operator'),
    };

    return reason === null ? '' : (labels[reason] ?? reason);
}
