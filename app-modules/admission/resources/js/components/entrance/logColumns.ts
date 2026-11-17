import type { ColumnDef } from '@tanstack/vue-table';
import { trans } from 'laravel-vue-i18n';
import { h } from 'vue';
import { col } from '@/components/admin/data-table';
import { Badge } from '@/components/ui/badge';
import { formatDateTime } from '@/lib/datetime';
import { personLabel } from '@/lib/personLabel';
import { cancelledFormat, logActor, logAnswers } from './logCells';
import type { LogRow } from './logCells';

export type { LogRow };

export function logColumns(timezone: string): ColumnDef<LogRow>[] {
    return [
        // No page to open: the holder anchors the row (and stays pinned while a
        // phone scrolls sideways), the ticket reference sits under the name.
        col.primary<LogRow>('holderName', {
            label: trans('Holder'),
            href: () => null,
            sub: (row) =>
                [personLabel(null, row.holderUsername), row.ticketReference]
                    .filter(Boolean)
                    .join(' · ') || null,
        }),
        col.custom<LogRow>('when', {
            label: trans('Time'),
            cell: (row) =>
                h(
                    'span',
                    { class: 'whitespace-nowrap tabular-nums' },
                    formatDateTime(row.scannedAt, {
                        dateStyle: 'short',
                        timeStyle: 'medium',
                        timeZone: timezone,
                    }),
                ),
        }),
        col.custom<LogRow>('result', {
            label: trans('Result'),
            cell: (row) =>
                h('div', { class: 'flex flex-col gap-1' }, [
                    h(
                        Badge,
                        {
                            variant:
                                row.result === 'accepted'
                                    ? 'secondary'
                                    : 'destructive',
                        },
                        () =>
                            `${row.direction === 'out' ? trans('Out') : trans('In')} · ${row.result === 'accepted' ? trans('Accepted') : trans('Rejected')}`,
                    ),
                    row.reason === null
                        ? null
                        : h(
                              'span',
                              { class: 'text-xs text-text-muted' },
                              row.reason,
                          ),
                    row.cancelledAt === null
                        ? null
                        : h(
                              Badge,
                              {
                                  variant: 'outline',
                                  'data-test': 'log-cancelled',
                              },
                              () =>
                                  trans('Cancelled :time', {
                                      time: formatDateTime(
                                          row.cancelledAt,
                                          cancelledFormat(row, timezone),
                                      ),
                                  }) +
                                  (row.cancelledByDeviceLabel === null
                                      ? ''
                                      : ` · ${row.cancelledByDeviceLabel}`) +
                                  (row.cancelledByNameTag === null
                                      ? ''
                                      : ` · ${row.cancelledByNameTag}`),
                          ),
                ]),
        }),
        col.text<LogRow>('checkpointName', {
            label: trans('Checkpoint'),
        }),
        col.custom<LogRow>('actor', {
            label: trans('Device / user'),
            cell: logActor,
        }),
        col.custom<LogRow>('checks', {
            label: trans('Checks'),
            priority: 'low',
            cell: (row) =>
                h(
                    'ul',
                    { class: 'text-xs text-text-muted' },
                    logAnswers(row).map((line) => h('li', {}, line)),
                ),
        }),
    ];
}
