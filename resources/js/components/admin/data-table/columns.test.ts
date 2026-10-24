import { afterEach, describe, expect, it, vi } from 'vitest';
import type { VNode } from 'vue';

vi.mock('laravel-vue-i18n', () => ({
    getActiveLanguage: () => 'en',
    trans: (key: string) => key,
}));

import { configureDateTime } from '@/lib/datetime';
import { col } from './columns';

type Row = { createdAt: string | null; dueOn: string | null };

/** The cell of one column, rendered the way the data table would call it. */
function cellOf(column: ReturnType<typeof col.date<Row>>, original: Row) {
    const cell = column.cell as (context: { row: { original: Row } }) => VNode;

    return cell({ row: { original } });
}

/**
 * #217: a console list prints a system timestamp in the reader's zone and
 * keeps the unambiguous instant beside it, in `<time datetime>`.
 */
describe('col.date', () => {
    afterEach(() => {
        configureDateTime({ timezone: null });
    });

    it('prints the instant in the reader’s zone and keeps it machine-readable', () => {
        configureDateTime({
            timezone: 'Europe/Berlin',
            dateFormat: 'DD.MM.YYYY',
            timeFormat: '24h',
        });

        const cell = cellOf(col.date<Row>('createdAt', { label: 'Placed' }), {
            createdAt: '2026-09-07T21:55:02+00:00',
            dueOn: null,
        });

        expect(cell.type).toBe('time');
        expect(cell.props?.datetime).toBe('2026-09-07T21:55:02+00:00');
        // 21:55 UTC is 23:55 in Berlin, and a second zone shift must not
        // happen on top of the one the offset already settles.
        expect(cell.children).toBe('07.09.2026 23:55');
    });

    it('prints a calendar date on its own day in every zone', () => {
        configureDateTime({
            timezone: 'America/Los_Angeles',
            dateFormat: 'DD.MM.YYYY',
        });

        const cell = cellOf(
            col.date<Row>('dueOn', { label: 'Due', style: 'date' }),
            { createdAt: null, dueOn: '2026-09-14' },
        );

        expect(cell.type).toBe('time');
        expect(cell.props?.datetime).toBe('2026-09-14');
        expect(cell.children).toBe('14.09.2026');
    });

    it('shows a dash, and no <time> element, for an absent value', () => {
        const cell = cellOf(col.date<Row>('createdAt', { label: 'Placed' }), {
            createdAt: null,
            dueOn: null,
        });

        expect(cell.type).toBe('span');
        expect(cell.props?.datetime).toBeUndefined();
        expect(cell.children).toBe('—');
    });
});
