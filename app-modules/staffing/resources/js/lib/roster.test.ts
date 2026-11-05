import { describe, expect, it, vi } from 'vitest';

const language = vi.hoisted(() => ({ value: 'en' }));

vi.mock('laravel-vue-i18n', () => ({
    getActiveLanguage: () => language.value,
}));

import {
    composeWindow,
    coverageTone,
    formatNightEnd,
    formatRange,
    groupByDay,
    newRole,
    shiftBody,
    wallClockTime,
} from './roster';

/** `Intl` writes a range's dash with thin spaces; they read as plain ones. */
const plain = (text: string): string =>
    text.replace(/[\u202f\u2009\u00a0]/g, ' ');

const shift = (over: Partial<Konventix.Staffing.Data.RosterShiftData>) =>
    ({
        id: 's',
        teamId: 't',
        title: 'Door',
        startsAt: '2026-11-20T18:00:00+01:00',
        endsAt: '2026-11-20T22:00:00+01:00',
        dayId: 'd1',
        state: 'published',
        version: 1,
        filled: 0,
        required: 2,
        coverage: 'gap',
        roles: [],
        ...over,
    }) as Konventix.Staffing.Data.RosterShiftData;

describe('groupByDay', () => {
    it('keeps the day order and parks shifts outside the calendar under "other"', () => {
        const days = [
            { dayId: 'd1', date: '2026-11-20', label: 'Fr' },
            { dayId: 'd2', date: '2026-11-21', label: 'Sa' },
        ];
        const groups = groupByDay(
            [
                shift({ id: 'b', dayId: 'd2' }),
                shift({ id: 'a' }),
                shift({ id: 'x', dayId: null }),
            ],
            days,
        );
        expect(groups.map((g) => g.key)).toEqual(['d1', 'd2', 'other']);
        expect(groups[2].shifts[0].id).toBe('x');
    });

    it('parks a day id the calendar does not know under "other" and orders each group by start', () => {
        const days = [{ dayId: 'd1', date: '2026-11-20', label: 'Fr' }];
        const groups = groupByDay(
            [
                shift({
                    id: 'late',
                    startsAt: '2026-11-20T20:00:00+01:00',
                }),
                shift({
                    id: 'early',
                    startsAt: '2026-11-20T09:00:00+01:00',
                }),
                shift({ id: 'ghost', dayId: 'gone' }),
            ],
            days,
        );

        expect(groups.map((g) => g.key)).toEqual(['d1', 'other']);
        expect(groups[0].shifts.map((s) => s.id)).toEqual(['early', 'late']);
        expect(groups[1].shifts.map((s) => s.id)).toEqual(['ghost']);
    });
});

describe('coverageTone', () => {
    it('maps coverage to a tone class', () => {
        expect(coverageTone('full')).toContain('success');
        expect(coverageTone('gap')).toContain('danger');
        expect(coverageTone('cancelled')).toContain('line-through');
    });
});

describe('formatRange', () => {
    it('renders start and end in the event timezone', () => {
        expect(
            plain(
                formatRange(
                    '2026-11-20T18:00:00+01:00',
                    '2026-11-20T22:00:00+01:00',
                    'Europe/Berlin',
                ),
            ),
        ).toBe('18:00 – 22:00');
    });

    it('words the range in the reader’s language', () => {
        language.value = 'de';

        expect(
            plain(
                formatRange(
                    '2026-11-20T18:00:00+01:00',
                    '2026-11-20T22:00:00+01:00',
                    'Europe/Berlin',
                ),
            ),
        ).toBe('18:00–22:00 Uhr');

        language.value = 'en';
    });

    it('marks an end on the next calendar day of the event with +1', () => {
        expect(
            plain(
                formatRange(
                    '2026-11-20T22:00:00+01:00',
                    '2026-11-21T02:00:00+01:00',
                    'Europe/Berlin',
                ),
            ),
        ).toBe('22:00 – 02:00 +1');
        // Same instant range, but both on one day on a Lisbon clock.
        expect(
            plain(
                formatRange(
                    '2026-11-20T22:00:00+01:00',
                    '2026-11-20T23:30:00+01:00',
                    'Europe/Berlin',
                ),
            ),
        ).toBe('22:00 – 23:30');
    });
});

describe('composeWindow', () => {
    it('joins the day and the two times into the wall-clock pair the server reads', () => {
        expect(composeWindow('2026-11-20', '18:00', '22:15')).toEqual({
            startsAt: '2026-11-20T18:00:00',
            endsAt: '2026-11-20T22:15:00',
        });
    });

    it('ends a night shift on the next morning, across a month end', () => {
        expect(composeWindow('2026-11-30', '22:00', '02:00')).toEqual({
            startsAt: '2026-11-30T22:00:00',
            endsAt: '2026-12-01T02:00:00',
        });
    });
});

describe('composeWindow across a DST change', () => {
    it('moves a start the spring change skips to the clock that exists', () => {
        expect(
            composeWindow('2026-03-29', '02:15', '05:00', 'Europe/Berlin'),
        ).toEqual({
            startsAt: '2026-03-29T03:15:00',
            endsAt: '2026-03-29T06:00:00',
        });
    });

    it('moves an end the spring change skips on its own', () => {
        expect(
            composeWindow('2026-03-29', '00:30', '02:15', 'Europe/Berlin'),
        ).toEqual({
            startsAt: '2026-03-29T00:30:00',
            endsAt: '2026-03-29T03:15:00',
        });
    });

    it('keeps the repeated autumn hour as typed, meaning its first occurrence', () => {
        expect(
            composeWindow('2026-10-25', '02:30', '05:00', 'Europe/Berlin'),
        ).toEqual({
            startsAt: '2026-10-25T02:30:00',
            endsAt: '2026-10-25T05:00:00',
        });
    });

    it('moves the end of a night shift the same way', () => {
        expect(
            composeWindow('2026-03-28', '22:00', '02:30', 'Europe/Berlin'),
        ).toEqual({
            startsAt: '2026-03-28T22:00:00',
            endsAt: '2026-03-29T03:30:00',
        });
    });
});

describe('wallClockTime', () => {
    it('reads an instant as the event timezone reads it, on a 24-hour clock', () => {
        expect(
            wallClockTime('2026-11-20T17:00:00+00:00', 'Europe/Berlin'),
        ).toBe('18:00');
    });
});

describe('shiftBody', () => {
    it('sends the fields ShiftInput reads and drops client-only keys', () => {
        const role = newRole({ id: 'r1', name: 'Scanner' });

        expect(
            shiftBody({
                teamId: 't1',
                title: 'Door',
                startsAt: '2026-11-20T18:00:00',
                endsAt: '2026-11-20T22:00:00',
                roles: [role],
                version: 3,
            }),
        ).toEqual({
            teamId: 't1',
            title: 'Door',
            startsAt: '2026-11-20T18:00:00',
            endsAt: '2026-11-20T22:00:00',
            roles: [
                {
                    id: 'r1',
                    name: 'Scanner',
                    admissionRole: 'crew',
                    requiredHeadcount: 1,
                },
            ],
            version: 3,
        });
    });

    it('leaves the version out for a new shift', () => {
        expect(
            shiftBody({
                teamId: 't',
                title: 'x',
                startsAt: 'a',
                endsAt: 'b',
                roles: [],
            }),
        ).not.toHaveProperty('version');
    });
});

describe('newRole', () => {
    it('gives every row its own key, so removing one keeps the others', () => {
        const keys = [newRole(), newRole(), newRole({ name: 'Bar' })].map(
            (role) => role.key,
        );

        expect(new Set(keys).size).toBe(3);
        expect(newRole().id).toBeNull();
    });
});

describe('formatNightEnd (#660)', () => {
    const berlin = 'Europe/Berlin';

    it('says nothing for a shift that ends on its own day', () => {
        expect(
            formatNightEnd('2026-11-20', '18:00', '22:00', berlin),
        ).toBeNull();
    });

    it('says nothing while a time or the day is missing', () => {
        expect(formatNightEnd('', '22:00', '02:00', berlin)).toBeNull();
        expect(formatNightEnd('2026-11-20', '', '02:00', berlin)).toBeNull();
        expect(formatNightEnd('2026-11-20', '22:00', '', berlin)).toBeNull();
    });

    it('words the next morning\u2019s date and time on the event\u2019s clock', () => {
        const text = formatNightEnd('2026-11-20', '22:00', '02:00', berlin);

        expect(text).toContain('Saturday');
        expect(text).toContain('21');
        expect(text).toContain('02:00');
    });

    it('crosses a month end', () => {
        expect(
            formatNightEnd('2026-11-30', '22:00', '02:00', berlin),
        ).toContain('December');
    });

    it('shows the clock that exists when the zone skips the end', () => {
        // 02:15 does not exist in Berlin on 2026-03-29; the editor sends
        // (and so shows) 03:15.
        expect(
            formatNightEnd('2026-03-28', '22:00', '02:15', berlin),
        ).toContain('03:15');
    });
});
