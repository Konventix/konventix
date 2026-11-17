import type { ColumnDef } from '@tanstack/vue-table';
import { trans } from 'laravel-vue-i18n';
import { h } from 'vue';
import { col } from '@/components/admin/data-table';
import type { BadgeVariants } from '@/components/ui/badge';
import { personLabel } from '@/lib/personLabel';
import { show as showMessage } from '@/routes/admin/messages';
import { channelLabel, messageStatusLabel } from '../../../lib/labels';

export type MessageRow = Konventix.Messaging.Data.MessageLogRowData;

/**
 * Status badge tone, one arm per `MessageStatus` case. `queued`/`held` share
 * the "still on its way" tone; `suppressed`, `skipped` and `withheld` read
 * as muted rather than as an error, since they are deliberate refusals
 * (preferences, the suppression list, an address that can never receive
 * mail, #354, or the off-production allowlist, #226), not failures.
 * `bounced` is a sent mail the receiving side returned (#562).
 */
const statusVariants: Record<string, BadgeVariants['variant']> = {
    sent: 'secondary',
    failed: 'destructive',
    bounced: 'destructive',
    queued: 'default',
    held: 'default',
    suppressed: 'outline',
    skipped: 'outline',
    withheld: 'outline',
};

/**
 * Sort-eligible columns must stay in sync with the allowlist in
 * `MessageLogAdminController::index()` (`queued_at`, `sent_at`, `failed_at`,
 * `status`).
 *
 * A function, not a constant: the headers are catalog lookups, and the
 * catalog is loaded after this module is imported (ADR-0068).
 */
export function messageColumns(): ColumnDef<MessageRow>[] {
    return [
        col.primary<MessageRow>('recipientEmail', {
            label: trans('Recipient'),
            href: (row) => showMessage(row.id),
            sub: (row) => personLabel(null, row.recipientUsername) || null,
        }),
        col.text<MessageRow>('brandName', {
            label: trans('Brand'),
            muted: true,
        }),
        col.text<MessageRow>('templateKey', {
            label: trans('Template'),
            muted: true,
            mono: true,
        }),
        col.text<MessageRow>('channel', {
            label: trans('Channel'),
            muted: true,
            text: (row) => channelLabel(row.channel),
        }),
        col.badge<MessageRow>('status', {
            label: trans('Status'),
            sortable: true,
            variant: (row) => statusVariants[row.status] ?? 'outline',
            text: (row) => messageStatusLabel(row.status),
        }),
        col.date<MessageRow>('queuedAt', {
            label: trans('Queued'),
            sortable: true,
            sortKey: 'queued_at',
        }),
        col.date<MessageRow>('sentAt', {
            label: trans('Sent'),
            sortable: true,
            sortKey: 'sent_at',
        }),
        col.custom<MessageRow>('lastError', {
            label: trans('Last error'),
            cell: (row) =>
                h(
                    'span',
                    { class: 'text-xs text-danger' },
                    row.lastError ?? '',
                ),
        }),
    ];
}
