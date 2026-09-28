import { describe, expect, it } from 'vitest';
import {
    clampMove,
    clampResize,
    hourBounds,
    layoutDay,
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
    it('clips a shift that crosses midnight to the displayed day', () => {
        const lanes = layoutDay(
            [s('n', '2026-11-20T22:00:00+01:00', '2026-11-21T02:00:00+01:00')],
            teams,
            '2026-11-20',
            tz,
        );
        expect(lanes[0].rows[0].blocks[0]).toMatchObject({
            startMin: 22 * 60,
            endMin: 24 * 60,
        });
    });
});

describe('hourBounds', () => {
    it('spans at least 08:00–24:00 and widens to the shifts', () => {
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
        ).toEqual({ startHour: 6, endHour: 24 });
    });
});

describe('snapping and clamping', () => {
    it('snaps to 15 minutes', () => {
        expect(snapMinutes(37)).toBe(30);
        expect(snapMinutes(38)).toBe(45);
    });
    it('keeps a moved block inside the day and at least 30 minutes long', () => {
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
    it('formats wall clock', () => {
        expect(toWallClock('2026-11-20', 1125)).toBe('2026-11-20T18:45:00');
    });
});
