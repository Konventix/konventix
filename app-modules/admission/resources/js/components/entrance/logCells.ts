import { trans } from 'laravel-vue-i18n';
import { formatDateTime } from '@/lib/datetime';
import { personLabel } from '@/lib/personLabel';

export type LogRow = Konventix.Admission.Data.CheckInLogRowData;

/** Who did it: the door's device with its name tag, or the console user. */
export function logActor(row: LogRow): string {
    if (row.source === 'console') {
        return personLabel(row.consoleUserName, row.consoleUserUsername) || '—';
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
export function cancelledFormat(
    row: LogRow,
    timezone: string,
): Intl.DateTimeFormatOptions {
    const day = (value: string | null) =>
        formatDateTime(value, { dateStyle: 'short', timeZone: timezone });

    return day(row.cancelledAt) === day(row.scannedAt)
        ? { timeStyle: 'short', timeZone: timezone }
        : { dateStyle: 'short', timeStyle: 'short', timeZone: timezone };
}
