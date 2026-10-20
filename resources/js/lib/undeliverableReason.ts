import { trans } from 'laravel-vue-i18n';

/** The reasons a suppression marks an account for (#529, #562). */
export const bounceReasons = ['hard_bounce', 'soft_bounce_repeated'];

/**
 * Why an address is marked as no longer receiving mail (#529); the stored
 * code stays the fallback for a reason added later.
 */
export function undeliverableReasonLabel(reason: string | null): string {
    const labels: Record<string, string> = {
        hard_bounce: trans('Hard bounce'),
        soft_bounce_repeated: trans('Repeated soft bounces'),
        operator: trans('Marked by an operator'),
    };

    return reason === null ? '' : (labels[reason] ?? reason);
}
