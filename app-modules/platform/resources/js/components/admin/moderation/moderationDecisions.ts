import { router } from '@inertiajs/vue3';
import { resolve } from '@/routes/admin/moderation/targets';

export type ModerationRow =
    Konventix.Platform.Data.Interactions.ModerationRowData;

/** One POST of the queue; the list stays where it is. */
export function post(
    url: string,
    data: Record<string, string | string[]> = {},
): void {
    router.post(url, data, { preserveScroll: true });
}

export function decide(
    row: ModerationRow,
    decision: 'upheld' | 'dismissed',
    resolution:
        'hidden' | 'removed' | 'subject_removed' | 'fields_reset' | 'none',
    extra: { reason?: string; fields?: string[] } = {},
): void {
    post(resolve([row.module, row.type, row.id]).url, {
        brand_id: row.brandId,
        decision,
        resolution,
        ...(extra.reason ? { reason: extra.reason } : {}),
        ...(extra.fields?.length ? { fields: extra.fields } : {}),
    });
}
