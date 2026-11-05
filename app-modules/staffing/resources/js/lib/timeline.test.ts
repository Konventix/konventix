import { describe, expect, it } from 'vitest';
import {
    clampMove,
    clampResize,
    existingMinutes,
    existingSpan,
    existingWindow,
    landingDate,
    existingWallClock,
    hourBounds,
    layoutDay,
    minutesOnDay,
    snapMinutes,
    toWallClock,
} from './timeline';

const tz = 'Europe/Berlin';
const teams = [
    {
        id: 't1',
        name: 'Door',
        area: null,
        requiresApproval: false,
        shiftCount: 2,
        crewCount: 0,
    },
];
const s = (id: string, start: string, end: string) =>
    ({
        id,
        teamId: 't1',
        title: id,
        startsAt: start,
        endsAt: end,
        dayId: 'd1',
        state: 'published',
        version: 1,
        filled: 1,
        required: 1,
        coverage: 'full',
        roles: [],
    }) as Konventix.Staffing.Data.RosterShiftData;

describe('layoutDay', () => {
    it('packs overlapping shifts of one team into sub-lanes', () => {
        const lanes = layoutDay(
            [
                s(
                    'a',
                    '2026-11-20T18:00:00+01:00',
                    '2026-11-20T22:00:00+01:00',
                ),
                s(
                    'b',
                    '2026-11-20T20:00:00+01:00',
                    '2026-11-20T23:00:00+01:00',
                ),
                s(
                    'c',
                    '2026-11-20T22:00:00+01:00',
                    '2026-11-20T23:30:00+01:00',
                ),
            ],
            teams,
            '2026-11-20',
            tz,
        );
        expect(lanes[0].rows).toHaveLength(2);
        expect(lanes[0].rows[0].blocks.map((b) => b.shiftId)).toEqual([
            'a',
            'c',
        ]);
        expect(lanes[0].rows[1].blocks.map((b) => b.shiftId)).toEqual(['b']);
    });
    it('keeps a night shift on the day it starts, through the night extension', () => {
        const lanes = layoutDay(
            [s('n', '2026-11-20T22:00:00+01:00', '2026-11-21T02:00:00+01:00')],
            teams,
            '2026-11-20',
            tz,
        );
        expect(lanes[0].rows[0].blocks[0]).toMatchObject({
            startMin: 22 * 60,
            endMin: 26 * 60,
        });
    });
    it('clips a shift that runs past the night extension at 06:00', () => {
        const lanes = layoutDay(
            [s('n', '2026-11-20T22:00:00+01:00', '2026-11-21T09:00:00+01:00')],
            teams,
            '2026-11-20',
            tz,
        );
        expect(lanes[0].rows[0].blocks[0].endMin).toBe(30 * 60);
    });
    it('leaves a shift that starts after midnight to the next day', () => {
        const lanes = layoutDay(
            [s('n', '2026-11-21T01:00:00+01:00', '2026-11-21T03:00:00+01:00')],
            teams,
            '2026-11-20',
            tz,
        );
        expect(lanes[0].rows).toHaveLength(0);
    });
});

describe('hourBounds', () => {
    it('spans at least 08:00 to 06:00 the next morning and widens to the shifts', () => {
        expect(
            hourBounds(
                [
                    s(
                        'a',
                        '2026-11-20T06:30:00+01:00',
                        '2026-11-20T09:00:00+01:00',
                    ),
                ],
                tz,
                '2026-11-20',
            ),
        ).toEqual({ startHour: 6, endHour: 30 });
    });
    it('keeps the night extension even with no shifts', () => {
        expect(hourBounds([], tz, '2026-11-20')).toEqual({
            startHour: 8,
            endHour: 30,
        });
    });
});

describe('snapping and clamping', () => {
    it('snaps to 15 minutes', () => {
        expect(snapMinutes(37)).toBe(30);
        expect(snapMinutes(38)).toBe(45);
    });
    it('keeps a moved block inside the day and resized ones at least 30 minutes long', () => {
        expect(
            clampMove(
                {
                    shiftId: 'a',
                    startMin: 1380,
                    endMin: 1440,
                    coverage: 'full',
                    title: 'a',
                    filled: 1,
                    required: 1,
                },
                120,
                0,
                1440,
            ),
        ).toEqual({ startMin: 1380, endMin: 1440 });
        expect(
            clampResize(
                {
                    shiftId: 'a',
                    startMin: 600,
                    endMin: 660,
                    coverage: 'full',
                    title: 'a',
                    filled: 1,
                    required: 1,
                },
                'end',
                -120,
                0,
                1440,
            ),
        ).toEqual({ startMin: 600, endMin: 630 });
    });
    it('moves a short block at its real length instead of stretching it to 30 minutes', () => {
        const short = {
            shiftId: 'a',
            startMin: 600,
            endMin: 615,
            coverage: 'full',
            title: 'a',
            filled: 1,
            required: 1,
        };
        expect(clampMove(short, 60, 0, 1440)).toEqual({
            startMin: 660,
            endMin: 675,
        });
        expect(clampMove(short, 2000, 0, 1440)).toEqual({
            startMin: 1425,
            endMin: 1440,
        });
    });
    it('moves a night block later within the extended range', () => {
        const night = {
            shiftId: 'a',
            startMin: 1320,
            endMin: 1560,
            coverage: 'full',
            title: 'a',
            filled: 1,
            required: 1,
        };
        expect(clampMove(night, 120, 480, 1800)).toEqual({
            startMin: 1440,
            endMin: 1680,
        });
    });
    it('formats wall clock', () => {
        expect(toWallClock('2026-11-20', 1125)).toBe('2026-11-20T18:45:00');
    });

    it('rolls a wall clock past midnight into the next day, also over a month end', () => {
        expect(toWallClock('2026-11-20', 1560)).toBe('2026-11-21T02:00:00');
        expect(toWallClock('2026-11-30', 1440)).toBe('2026-12-01T00:00:00');
        expect(toWallClock('2026-12-31', 1470)).toBe('2027-01-01T00:30:00');
    });
});

describe('daylight saving time', () => {
    it('leaves a clock that exists unchanged', () => {
        expect(existingWallClock('2026-03-29T01:45:00', tz)).toBe(
            '2026-03-29T01:45:00',
        );
        expect(existingWallClock('2026-03-29T03:00:00', tz)).toBe(
            '2026-03-29T03:00:00',
        );
    });
    it('moves a clock the spring change skips to the one that exists', () => {
        expect(existingWallClock('2026-03-29T02:15:00', tz)).toBe(
            '2026-03-29T03:15:00',
        );
    });
    it('does the same in minutes of the displayed day', () => {
        expect(existingMinutes('2026-03-29', 2 * 60 + 15, tz)).toBe(
            3 * 60 + 15,
        );
        expect(existingMinutes('2026-03-29', 4 * 60, tz)).toBe(4 * 60);
        expect(existingMinutes('2026-11-20', 2 * 60 + 15, tz)).toBe(
            2 * 60 + 15,
        );
    });
    it('keeps a clock that occurs twice when the clocks go back', () => {
        expect(existingWallClock('2026-10-25T02:30:00', tz)).toBe(
            '2026-10-25T02:30:00',
        );
    });
});

describe('a shift across a DST change', () => {
    it('drags the end along when the start falls into the skipped hour', () => {
        expect(
            existingWindow('2026-03-29T02:15:00', '2026-03-29T05:00:00', tz),
        ).toEqual({
            startsAt: '2026-03-29T03:15:00',
            endsAt: '2026-03-29T06:00:00',
        });
        expect(existingSpan('2026-03-29', 2 * 60 + 15, 5 * 60, tz)).toEqual({
            startMin: 3 * 60 + 15,
            endMin: 6 * 60,
        });
    });
    it('leaves a window that never touches the gap alone', () => {
        expect(
            existingWindow('2026-03-29T04:00:00', '2026-03-29T06:00:00', tz),
        ).toEqual({
            startsAt: '2026-03-29T04:00:00',
            endsAt: '2026-03-29T06:00:00',
        });
    });
    it('keeps the repeated hour of the autumn change as typed (first occurrence)', () => {
        expect(
            existingWindow('2026-10-25T02:30:00', '2026-10-25T04:00:00', tz),
        ).toEqual({
            startsAt: '2026-10-25T02:30:00',
            endsAt: '2026-10-25T04:00:00',
        });
        expect(existingSpan('2026-10-25', 2 * 60 + 30, 4 * 60, tz)).toEqual({
            startMin: 2 * 60 + 30,
            endMin: 4 * 60,
        });
    });
});

describe('landingDate', () => {
    it('is the displayed day for a start within it', () => {
        expect(landingDate('2026-11-20', 22 * 60)).toBe('2026-11-20');
    });
    it('is the next day for a start in the +1 area', () => {
        expect(landingDate('2026-11-20', 25 * 60)).toBe('2026-11-21');
        expect(landingDate('2026-11-30', 24 * 60 + 15)).toBe('2026-12-01');
    });
});

describe('minutesOnDay', () => {
    it('counts minutes of the displayed day on the event clock, unclipped', () => {
        expect(
            minutesOnDay('2026-11-20T18:30:00+01:00', '2026-11-20', tz),
        ).toBe(1110);
        // 02:00 the next morning is past 24 h, not clipped to the day.
        expect(
            minutesOnDay('2026-11-21T02:00:00+01:00', '2026-11-20', tz),
        ).toBe(1560);
        // The same instant seen from the next day's grid is before its start.
        expect(
            minutesOnDay('2026-11-20T23:00:00+01:00', '2026-11-21', tz),
        ).toBe(-60);
    });

    it('reads the clock of the event, not the offset of the instant', () => {
        expect(minutesOnDay('2026-11-20T17:00:00Z', '2026-11-20', tz)).toBe(
            1080,
        );
    });
});
