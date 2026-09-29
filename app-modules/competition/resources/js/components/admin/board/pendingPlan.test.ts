import { describe, expect, it } from 'vitest';
import {
    changedStagePayloads,
    discardAll,
    pendingFromMove,
    pendingFromResize,
} from './pendingPlan';

const MINUTE = 60_000;

const block = {
    stageId: 'stage-1',
    name: 'Round of 16',
    plannedStartsAt: '2026-11-20T20:00:00.000Z',
    plannedEndsAt: '2026-11-20T21:00:00.000Z',
    rounds: [
        { key: '|1', turnaround: 55, reserve: 10, playMinutes: 30 },
        { key: '|2', turnaround: 65, reserve: 15, playMinutes: 30 },
    ],
    plan: {
        plannedStartsAt: null,
        turnaroundMinutes: 45,
        reserveMinutes: 10,
        entrantCountOverride: null,
        leaderboardMinutes: null,
        calibrate: true,
        notes: null,
        roundOverrides: [],
    },
} as unknown as Konventix.Competition.Data.BoardBlockData;

const range = { start: 0, end: 600 * MINUTE }; // one minute per pixel at 600px

describe('pendingFromMove', () => {
    it('keeps the span but snaps the new start, keyed by stage', () => {
        const pending = pendingFromMove(block, 13, range, 600);

        expect(pending.name).toBe('Round of 16');
        expect(pending.startsAt).toBe(
            Date.parse(block.plannedStartsAt) + 15 * MINUTE,
        );
        expect(pending.endsAt - pending.startsAt).toBe(
            Date.parse(block.plannedEndsAt) - Date.parse(block.plannedStartsAt),
        );
        expect(pending.payload.plannedStartsAt).toBe(
            new Date(pending.startsAt).toISOString(),
        );
        expect(pending.payload.roundOverrides).toEqual({});
    });
});

describe('pendingFromResize', () => {
    it('keeps the start and scales the round overrides to the new span', () => {
        const pending = pendingFromResize(block, -30, range, 600);

        expect(pending.startsAt).toBe(Date.parse(block.plannedStartsAt));
        expect(pending.endsAt).toBe(pending.startsAt + 30 * MINUTE);
        expect(pending.payload.roundOverrides).toEqual({
            '|1': { turnaround: 30, reserve: 5 },
            '|2': { turnaround: 33, reserve: 8 },
        });
        expect(pending.payload.plannedStartsAt).toBe(
            block.plan.plannedStartsAt,
        );
    });

    it('never shrinks a round below five minutes', () => {
        const pending = pendingFromResize(block, -100_000, range, 600);

        expect(pending.endsAt - pending.startsAt).toBe(5 * MINUTE);
    });
});

describe('changedStagePayloads', () => {
    it('extracts one [stageId, payload] pair per changed stage, in order', () => {
        const a = pendingFromMove(block, 13, range, 600);
        const secondBlock = {
            ...block,
            stageId: 'stage-2',
        } as unknown as Konventix.Competition.Data.BoardBlockData;
        const b = pendingFromMove(secondBlock, -60, range, 600);

        const pairs = changedStagePayloads({
            'stage-1': a,
            'stage-2': b,
        });

        expect(pairs).toEqual([
            ['stage-1', a.payload],
            ['stage-2', b.payload],
        ]);
    });

    it('is empty for no pending changes', () => {
        expect(changedStagePayloads({})).toEqual([]);
    });
});

describe('discardAll', () => {
    it('clears every pending change', () => {
        expect(discardAll()).toEqual({});
    });
});
