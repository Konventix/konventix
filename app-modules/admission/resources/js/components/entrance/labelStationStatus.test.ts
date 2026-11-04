import { describe, expect, it, vi } from 'vitest';
import {
    printerStateClass,
    printerStateLabel,
    showsPrinter,
    statusClass,
    statusLabel,
    warningText,
} from './labelStationStatus';

vi.mock('laravel-vue-i18n', () => ({
    trans: (key: string, replacements: Record<string, string> = {}) =>
        Object.entries(replacements).reduce(
            (text, [name, value]) => text.replace(`:${name}`, value),
            key,
        ),
}));

type Row = Konventix.Admission.Data.LabelStationRowData;

const row = (overrides: Partial<Row> = {}): Row =>
    ({
        status: 'active',
        openJobs: 2,
        printerState: null,
        warning: null,
        ...overrides,
    }) as Row;

describe('station status', () => {
    it('colours and words each status', () => {
        expect(statusClass('active')).toBe('text-success');
        expect(statusClass('revoked')).toBe('text-danger');
        expect(statusClass('expired')).toBe('text-text-muted');
        expect(statusLabel('active')).toBe('Active');
        expect(statusLabel('revoked')).toBe('Revoked');
        expect(statusLabel('expired')).toBe('Expired');
    });
});

describe('printerStateLabel', () => {
    it('words each reported state', () => {
        expect(printerStateLabel('idle')).toBe('Ready');
        expect(printerStateLabel('printing')).toBe('Printing');
        expect(printerStateLabel('stopped')).toBe('Stopped');
        expect(printerStateLabel('unknown')).toBe('Unknown');
    });

    it('reads a station that never reported (an older client) as unknown', () => {
        expect(printerStateLabel(null)).toBe('Unknown');
    });

    it('marks only a stopped printer as a problem', () => {
        expect(printerStateClass('stopped')).toBe('text-danger');
        expect(printerStateClass('idle')).toBe('');
        expect(printerStateClass(null)).toBe('');
    });
});

describe('warningText', () => {
    it('says nothing without a warning', () => {
        expect(warningText(row())).toBeNull();
    });

    it('names the waiting labels and the stopped printer', () => {
        expect(warningText(row({ warning: 'printer_stopped' }))).toContain(
            '2 label(s) are waiting, but the printer is stopped',
        );
    });

    it('names the waiting labels and the silent station', () => {
        expect(
            warningText(row({ warning: 'not_seen', openJobs: 5 })),
        ).toContain(
            '5 label(s) are waiting, but the station has not been seen',
        );
    });
});

describe('showsPrinter', () => {
    it('shows printer details for active stations only', () => {
        expect(showsPrinter(row())).toBe(true);
        expect(showsPrinter(row({ status: 'revoked' }))).toBe(false);
        expect(showsPrinter(row({ status: 'expired' }))).toBe(false);
    });
});
