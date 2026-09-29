import type { AxisRange } from './boardAxis';
import type { StagePlanPayload } from './boardDrag';
import { movedStart, planPayload, scaleRounds } from './boardDrag';

type Block = Konventix.Competition.Data.BoardBlockData;

export type Pending = {
    name: string;
    startsAt: number;
    endsAt: number;
    payload: StagePlanPayload;
};

/**
 * The pure half of `usePendingPlans.ts`: what a move or resize drag would
 * change, and what `save()` sends, kept free of the `ref()` and the router
 * so Vitest can exercise the pending-plan bookkeeping directly the same way
 * `boardDrag.test.ts` exercises the arithmetic these builders call.
 */
export function pendingFromMove(
    block: Block,
    deltaPx: number,
    range: AxisRange,
    width: number,
): Pending {
    const start = movedStart(
        Date.parse(block.plannedStartsAt),
        deltaPx,
        range,
        width,
    );
    const span =
        Date.parse(block.plannedEndsAt) - Date.parse(block.plannedStartsAt);

    return {
        name: block.name,
        startsAt: start,
        endsAt: start + span,
        payload: planPayload(block.plan, {
            plannedStartsAt: new Date(start).toISOString(),
        }),
    };
}

export function pendingFromResize(
    block: Block,
    deltaPx: number,
    range: AxisRange,
    width: number,
): Pending {
    const start = Date.parse(block.plannedStartsAt);
    const oldSpan = (Date.parse(block.plannedEndsAt) - start) / 60_000;
    const perPixel =
        width <= 0 ? 0 : (range.end - range.start) / width / 60_000;
    const newSpan = Math.max(5, oldSpan + deltaPx * perPixel);
    const overrides = scaleRounds(
        block.rounds.map((round) => ({
            key: round.key,
            turnaround: round.turnaround,
            reserve: round.reserve,
            playMinutes: round.playMinutes,
        })),
        oldSpan,
        newSpan,
    );

    return {
        name: block.name,
        startsAt: start,
        endsAt: start + newSpan * 60_000,
        payload: planPayload(block.plan, { roundOverrides: overrides }),
    };
}

/**
 * What `save()` sends: one `[stageId, payload]` pair per changed stage, in
 * insertion order — the "one `plan` PUT per changed stage" contract, made
 * testable without a router.
 */
export function changedStagePayloads(
    pending: Record<string, Pending>,
): Array<[string, StagePlanPayload]> {
    return Object.entries(pending).map(([stageId, change]) => [
        stageId,
        change.payload,
    ]);
}

export function discardAll(): Record<string, Pending> {
    return {};
}
