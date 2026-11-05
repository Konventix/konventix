import { describe, expect, it } from 'vitest';
import {
    addDays,
    boundsFromInstants,
    boundsFromWallClock,
    isCalendarDate,
    suggestNextDay,
    withinBounds,
} from './suggestDay';

const event = { first: '2026-11-20', last: '2026-11-22' };

describe('addDays', () => {
    it('crosses month and year ends', () => {
        expect(addDays('2026-11-30', 1)).toBe('2026-12-01');
        expect(addDays('2026-12-31', 1)).toBe('2027-01-01');
        expect(addDays('2028-02-28', 1)).toBe('2028-02-29');
        expect(addDays('2026-03-01', -1)).toBe('2026-02-28');
    });

    it('steps exactly one calendar day over a DST change', () => {
        // Berlin springs forward on 2026-03-29 and falls back on 2026-10-25;
        // a calendar date has no hours to lose.
        expect(addDays('2026-03-28', 1)).toBe('2026-03-29');
        expect(addDays('2026-03-29', 1)).toBe('2026-03-30');
        expect(addDays('2026-10-24', 1)).toBe('2026-10-25');
        expect(addDays('2026-10-25', 1)).toBe('2026-10-26');
    });
});

describe('isCalendarDate', () => {
    it('accepts only real dates', () => {
        expect(isCalendarDate('2026-11-20')).toBe(true);
        expect(isCalendarDate('2026-02-30')).toBe(false);
        expect(isCalendarDate('2026-11-2')).toBe(false);
        expect(isCalendarDate('')).toBe(false);
        expect(isCalendarDate(null)).toBe(false);
    });
});

describe('bounds', () => {
    it('reads a wall clock as typed, whatever the zone of this machine', () => {
        expect(
            boundsFromWallClock('2026-11-20 18:00:00', '2026-11-22T13:00'),
        ).toEqual(event);
        expect(boundsFromWallClock('', 'nonsense')).toEqual({
            first: null,
            last: null,
        });
    });

    it('puts an instant on the event’s own day, not the reader’s', () => {
        // 23:30 in Berlin is 22:30 UTC the same evening, and 00:30 the next
        // day in Helsinki: the event's clock decides.
        expect(
            boundsFromInstants(
                '2026-11-20T23:30:00+01:00',
                '2026-11-22T00:30:00+01:00',
                'Europe/Berlin',
            ),
        ).toEqual(event);
        expect(
            boundsFromInstants(
                '2026-11-20T22:30:00Z',
                '2026-11-21T22:30:00Z',
                'Europe/Berlin',
            ),
        ).toEqual({ first: '2026-11-20', last: '2026-11-21' });
        expect(
            boundsFromInstants(
                '2026-11-20T22:30:00Z',
                '2026-11-21T22:30:00Z',
                'Pacific/Auckland',
            ),
        ).toEqual({ first: '2026-11-21', last: '2026-11-22' });
    });

    it('has no day for a missing instant or an unknown zone', () => {
        expect(boundsFromInstants(null, '', 'Europe/Berlin')).toEqual({
            first: null,
            last: null,
        });
        expect(
            boundsFromInstants('2026-11-20T10:00:00Z', null, 'Not/AZone'),
        ).toEqual({ first: null, last: null });
    });

    it('does not limit on an absent bound', () => {
        expect(withinBounds('2030-01-01', { first: null, last: null })).toBe(
            true,
        );
        expect(withinBounds('2026-11-19', event)).toBe(false);
        expect(withinBounds('2026-11-22', event)).toBe(true);
    });
});

describe('suggestNextDay', () => {
    it('starts an event without days on its first day', () => {
        expect(suggestNextDay([], event)).toBe('2026-11-20');
    });

    it('offers nothing when there is neither a day nor a start', () => {
        expect(suggestNextDay([])).toBe('');
        expect(suggestNextDay([], { first: null, last: '2026-11-22' })).toBe(
            '',
        );
    });

    it('follows the latest day, in whatever order the days were typed', () => {
        expect(suggestNextDay(['2026-11-20'], event)).toBe('2026-11-21');
        expect(suggestNextDay(['2026-11-21', '2026-11-20'], event)).toBe(
            '2026-11-22',
        );
        expect(suggestNextDay(['2026-11-20', '2026-11-21'], event)).toBe(
            '2026-11-22',
        );
    });

    it('builds a whole event with repeated suggestions', () => {
        const days: string[] = [];

        for (let n = 0; n < 3; n += 1) {
            days.push(suggestNextDay(days, event));
        }

        expect(days).toEqual(['2026-11-20', '2026-11-21', '2026-11-22']);
        expect(suggestNextDay(days, event)).toBe('');
    });

    it('continues past the end of an event that has no end date', () => {
        expect(
            suggestNextDay(['2026-11-30'], { first: '2026-11-20', last: null }),
        ).toBe('2026-12-01');
        expect(suggestNextDay(['2026-11-30'])).toBe('2026-12-01');
    });

    it('never leaves the event: a gap inside it, else nothing', () => {
        expect(suggestNextDay(['2026-11-20', '2026-11-22'], event)).toBe(
            '2026-11-21',
        );
        expect(suggestNextDay(['2026-11-22'], event)).toBe('2026-11-20');
        expect(
            suggestNextDay(['2026-11-20', '2026-11-21', '2026-11-22'], event),
        ).toBe('');
    });

    it('joins an event that starts later than the days that are there', () => {
        expect(suggestNextDay(['2026-10-01'], event)).toBe('2026-11-20');
    });

    it('ignores half-typed dates', () => {
        expect(suggestNextDay(['', '2026-11-2', '2026-02-30'], event)).toBe(
            '2026-11-20',
        );
    });

    it('steps over a month and a DST change', () => {
        expect(
            suggestNextDay(['2026-03-28', '2026-03-29'], {
                first: '2026-03-27',
                last: null,
            }),
        ).toBe('2026-03-30');
        expect(
            suggestNextDay(['2026-10-31'], { first: '2026-10-01', last: null }),
        ).toBe('2026-11-01');
    });

    it('is not fooled by a one-day event that is already entered', () => {
        expect(
            suggestNextDay(['2026-11-20'], {
                first: '2026-11-20',
                last: '2026-11-20',
            }),
        ).toBe('');
    });
});
