import { router } from '@inertiajs/vue3';
import type { ColumnDef } from '@tanstack/vue-table';
import { trans } from 'laravel-vue-i18n';
import { col } from '@/components/admin/data-table';
import type { RowAction } from '@/lib/rowActions';
import { show as showMessage } from '@/routes/admin/messages';
import { lift } from '@/routes/admin/suppressions';
import { suppressionReasonLabel } from '../../../lib/labels';

export type SuppressionRow = Konventix.Messaging.Data.SuppressionRowData;

/** "Sperre aufheben" for a live row only; it asks first (§8.4). */
function actionsFor(row: SuppressionRow): RowAction[] {
    if (row.liftedAt !== null) {
        return [];
    }

    return [
        {
            label: trans('Lift suppression'),
            ariaLabel: trans('Lift the suppression of :address', {
                address: row.email,
            }),
            // Risky but reversible, so not styled as destructive; it asks first.
            confirm: {
                title: trans('Lift suppression?'),
                body: trans(
                    'Konventix sends :address mail from :brand again. An account marked undeliverable because of it loses the mark.',
                    { address: row.email, brand: row.brandName },
                ),
                confirmLabel: trans('Lift suppression'),
                cancelLabel: trans('Cancel'),
            },
            onSelect: () =>
                router.post(lift(row.id).url, {}, { preserveScroll: true }),
        },
    ];
}

/**
 * Sort-eligible columns stay in sync with the allowlist in
 * `SuppressionAdminController::index()` (`suppressed_at`, `lifted_at`,
 * `email`). A function: the headers are catalog lookups (ADR-0068).
 */
export function suppressionColumns(): ColumnDef<SuppressionRow>[] {
    return [
        col.primary<SuppressionRow>('email', {
            label: trans('Address'),
            sortable: true,
            href: () => null,
        }),
        col.text<SuppressionRow>('brandName', {
            label: trans('Brand'),
            muted: true,
        }),
        col.text<SuppressionRow>('reasonCode', {
            label: trans('Reason'),
            text: (row) => suppressionReasonLabel(row.reasonCode),
        }),
        col.link<SuppressionRow>('bounceMessageId', {
            label: trans('Bounce'),
            href: (row) =>
                row.bounceMessageId === null
                    ? null
                    : showMessage(row.bounceMessageId),
            text: (row) =>
                row.bounceMessageId === null ? '—' : trans('View mail'),
        }),
        col.date<SuppressionRow>('suppressedAt', {
            label: trans('Suppressed since'),
            sortable: true,
            sortKey: 'suppressed_at',
        }),
        col.date<SuppressionRow>('liftedAt', {
            label: trans('Lifted on'),
            sortable: true,
            sortKey: 'lifted_at',
        }),
        col.actions<SuppressionRow>(actionsFor, {
            label: (row) =>
                trans('Actions for :subject', { subject: row.email }),
        }),
    ];
}
