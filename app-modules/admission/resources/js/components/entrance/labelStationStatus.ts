import { trans } from 'laravel-vue-i18n';

type Row = Konventix.Admission.Data.LabelStationRowData;

/**
 * What the Label stations tab says about a station's status and printer
 * (#655, label-station#3), kept out of the page so vitest can prove it.
 */

export function statusClass(status: Row['status']): string {
    return status === 'active'
        ? 'text-success'
        : status === 'revoked'
          ? 'text-danger'
          : 'text-text-muted';
}

export function statusLabel(status: Row['status']): string {
    return status === 'active'
        ? trans('Active')
        : status === 'revoked'
          ? trans('Revoked')
          : trans('Expired');
}

/**
 * The printer's state as the client last reported it. A station that never
 * reported (an older client, or not yet) reads as unknown, like a client that
 * could not tell.
 */
export function printerStateLabel(state: Row['printerState']): string {
    switch (state) {
        case 'idle':
            return trans('Ready');
        case 'printing':
            return trans('Printing');
        case 'stopped':
            return trans('Stopped');
        default:
            return trans('Unknown');
    }
}

export function printerStateClass(state: Row['printerState']): string {
    return state === 'stopped' ? 'text-danger' : '';
}

/** The warning for a station whose open jobs are not being printed, or null. */
export function warningText(row: Row): string | null {
    switch (row.warning) {
        case 'printer_stopped':
            return trans(
                ':count label(s) are waiting, but the printer is stopped. Check the paper and the printer’s status light.',
                { count: String(row.openJobs) },
            );
        case 'not_seen':
            return trans(
                ':count label(s) are waiting, but the station has not been seen for a while. Check the Raspberry Pi and the network.',
                { count: String(row.openJobs) },
            );
        default:
            return null;
    }
}

/** Whether the page should show the printer details at all (active stations only). */
export function showsPrinter(row: Row): boolean {
    return row.status === 'active';
}
