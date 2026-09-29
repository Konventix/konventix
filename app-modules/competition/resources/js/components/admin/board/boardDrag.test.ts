import { describe, expect, it } from 'vitest';
import { movedStart, planPayload, scaleRounds, snap } from './boardDrag';

const MINUTE = 60_000;

describe('board drag', () => {
    it('snaps to five minutes', () => {
        expect(snap(7.5 * MINUTE)).toBe(10 * MINUTE);
        expect(snap(7.4 * MINUTE)).toBe(5 * MINUTE);
    });

    it('moves a start by the dragged pixels, snapped', () => {
        const event = { start: 0, end: 600 * MINUTE }; // one minute per pixel at 600px
        expect(movedStart(60 * MINUTE, 13, event, 600)).toBe(75 * MINUTE);
    });

    it('scales turnarounds and reserves proportionally, never below the play time', () => {
        expect(
            scaleRounds(
                [
                    { key: '|1', turnaround: 55, reserve: 10, playMinutes: 30 },
                    { key: '|2', turnaround: 65, reserve: 15, playMinutes: 30 },
                ],
                145,
                72.5,
            ),
        ).toEqual({
            '|1': { turnaround: 30, reserve: 5 },
            '|2': { turnaround: 33, reserve: 8 },
        });
    });

    it('builds the plan payload from the block plan and the change', () => {
        const plan = {
            plannedStartsAt: null,
            turnaroundMinutes: 45,
            reserveMinutes: 10,
            entrantCountOverride: null,
            leaderboardMinutes: null,
            calibrate: true,
            notes: null,
            roundOverrides: [],
        } as unknown as Konventix.Competition.Data.BoardPlanData;

        expect(
            planPayload(plan, { plannedStartsAt: '2026-11-20T20:00:00.000Z' }),
        ).toEqual({
            plannedStartsAt: '2026-11-20T20:00:00.000Z',
            turnaroundMinutes: 45,
            reserveMinutes: 10,
            entrantCountOverride: null,
            leaderboardMinutes: null,
            calibrate: true,
            notes: null,
            roundOverrides: {},
        });
    });
});
