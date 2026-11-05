import { describe, expect, it } from 'vitest';
import { nextEventDay } from './eventDays';
import type { EventDayRow } from './eventDays';

const start = '2026-11-20 18:00:00';
const end = '2026-11-22 13:00:00';

const row = (date: string, ends: string | null = null): EventDayRow => ({
    date,
    label: null,
    day_ends_at: ends,
});

describe('nextEventDay', () => {
    it('starts at the event’s beginning when there are no days', () => {
        expect(nextEventDay([], start, end)).toEqual(row('2026-11-20'));
    });

    it('leaves the date empty when the event has no beginning', () => {
        expect(nextEventDay([], '', '')).toEqual(row(''));
    });

    it('takes the day after the last one and its "Day ends at"', () => {
        expect(
            nextEventDay(
                [row('2026-11-20', '03:00'), row('2026-11-21', '05:00')],
                start,
                end,
            ),
        ).toEqual(row('2026-11-22', '05:00'));
    });

    it('takes "Day ends at" from the latest date, not the last row', () => {
        expect(
            nextEventDay(
                [row('2026-11-21', '05:00'), row('2026-11-20', '03:00')],
                start,
                end,
            ),
        ).toEqual(row('2026-11-22', '05:00'));
    });

    it('does not carry a time onto an empty date', () => {
        expect(
            nextEventDay(
                [
                    row('2026-11-20', '03:00'),
                    row('2026-11-21'),
                    row('2026-11-22'),
                ],
                start,
                end,
            ),
        ).toEqual(row(''));
    });

    it('keeps adding days without an end date', () => {
        expect(nextEventDay([row('2026-11-30')], start, '')).toEqual(
            row('2026-12-01'),
        );
    });
});
