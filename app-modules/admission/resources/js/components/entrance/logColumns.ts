import type { ColumnDef } from '@tanstack/vue-table';
import { trans } from 'laravel-vue-i18n';
import { h } from 'vue';
import { formatDateTime } from '@/lib/datetime';

export type LogRow = Konventix.Admission.Data.CheckInLogRowData;

/** Who did it: the door's device with its name tag, or the console user. */
export function logActor(row: LogRow): string {
    if (row.source === 'console') {
        return row.consoleUserName ?? '—';
    }

    return (
        [row.deviceLabel, row.nameTag]
            .filter((part) => part !== null && part !== '')
            .join(' · ') || '—'
    );
}

/**
 * `label: outcome` per answered check, event-wide ones marked; a check that
 * no longer exists shows as "Removed check (key)". Empty when nothing was asked.
 */
export function logAnswers(row: LogRow): string[] {
    return row.answers.map((answer) => {
        const name =
            answer.label ?? `${trans('Removed check')} (${answer.key})`;

        return `${name}${answer.source === 'event' ? ' *' : ''}: ${trans(answer.outcome === 'confirmed' ? 'Confirmed' : 'Refused')}`;
    });
}

/** Time only, or date and time when the undo fell on another local day than the scan. */
function cancelledFormat(
    row: LogRow,
    timezone: string,
): Intl.DateTimeFormatOptions {
    const day = (value: string | null) =>
        formatDateTime(value, { dateStyle: 'short', timeZone: timezone });

    return day(row.cancelledAt) === day(row.scannedAt)
        ? { timeStyle: 'short', timeZone: timezone }
        : { dateStyle: 'short', timeStyle: 'short', timeZone: timezone };
}

const resultClasses: Record<string, string> = {
    accepted: 'bg-success/15 text-success',
    rejected: 'bg-danger/15 text-danger',
};

export function logColumns(timezone: string): ColumnDef<LogRow>[] {
    return [
        {
            id: 'when',
            header: trans('Time'),
            cell: ({ row }) =>
                h(
                    'span',
                    { class: 'whitespace-nowrap tabular-nums' },
                    formatDateTime(row.original.scannedAt, {
                        dateStyle: 'short',
                        timeStyle: 'medium',
                        timeZone: timezone,
                    }),
                ),
        },
        {
            id: 'holder',
            header: trans('Holder'),
            cell: ({ row }) =>
                h('div', { class: 'flex flex-col' }, [
                    h('span', {}, row.original.holderName ?? '—'),
                    h(
                        'span',
                        { class: 'font-mono text-xs text-text-muted' },
                        row.original.ticketReference ?? '',
                    ),
                ]),
        },
        {
            id: 'result',
            header: trans('Result'),
            cell: ({ row }) =>
                h('div', { class: 'flex flex-col gap-1' }, [
                    h(
                        'span',
                        {
                            class: `inline-flex w-fit rounded px-2 py-0.5 text-xs font-medium ${resultClasses[row.original.result] ?? 'bg-subtle text-text'}`,
                        },
                        `${row.original.direction === 'out' ? trans('Out') : trans('In')} · ${row.original.result === 'accepted' ? trans('Accepted') : trans('Rejected')}`,
                    ),
                    row.original.reason === null
                        ? null
                        : h(
                              'span',
                              { class: 'text-xs text-text-muted' },
                              row.original.reason,
                          ),
                    row.original.cancelledAt === null
                        ? null
                        : h(
                              'span',
                              {
                                  class: 'inline-flex w-fit rounded bg-subtle px-2 py-0.5 text-xs text-text',
                                  'data-test': 'log-cancelled',
                              },
                              trans('Cancelled :time', {
                                  time: formatDateTime(
                                      row.original.cancelledAt,
                                      {
                                          timeStyle: 'short',
                                          timeZone: timezone,
                                      },
                                  ),
                              }) +
                                  (row.original.cancelledByDeviceLabel === null
                                      ? ''
                                      : ` · ${row.original.cancelledByDeviceLabel}`) +
                                  (row.original.cancelledByNameTag === null
                                      ? ''
                                      : ` · ${row.original.cancelledByNameTag}`),
                          ),
                ]),
        },
        {
            id: 'checkpoint',
            header: trans('Checkpoint'),
            cell: ({ row }) =>
                h('span', {}, row.original.checkpointName ?? '—'),
        },
        {
            id: 'actor',
            header: trans('Device / user'),
            cell: ({ row }) => h('span', {}, logActor(row.original)),
        },
        {
            id: 'checks',
            header: trans('Checks'),
            cell: ({ row }) =>
                h(
                    'ul',
                    { class: 'text-xs text-text-muted' },
                    logAnswers(row.original).map((line) => h('li', {}, line)),
                ),
        },
    ];
}
