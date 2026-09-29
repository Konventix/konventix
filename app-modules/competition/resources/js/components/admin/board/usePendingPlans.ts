import { router } from '@inertiajs/vue3';
import { ref } from 'vue';
import { useUnsavedChanges } from '@/composables/useUnsavedChanges';
import { plan as planRoute } from '@/routes/admin/competition-stages';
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
 * A drag is a pending change, not a write per pixel (board design §7.3,
 * ADR-0038): the page lists what would change, with Save and Discard, and
 * the unsaved-changes guard holds navigation until one of them is pressed.
 */
export function usePendingPlans() {
    const pending = ref<Record<string, Pending>>({});

    useUnsavedChanges(() => Object.keys(pending.value).length > 0);

    function move(
        block: Block,
        deltaPx: number,
        range: AxisRange,
        width: number,
    ): void {
        const start = movedStart(
            Date.parse(block.plannedStartsAt),
            deltaPx,
            range,
            width,
        );
        const span =
            Date.parse(block.plannedEndsAt) - Date.parse(block.plannedStartsAt);

        pending.value[block.stageId] = {
            name: block.name,
            startsAt: start,
            endsAt: start + span,
            payload: planPayload(block.plan, {
                plannedStartsAt: new Date(start).toISOString(),
            }),
        };
    }

    function resize(
        block: Block,
        deltaPx: number,
        range: AxisRange,
        width: number,
    ): void {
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

        pending.value[block.stageId] = {
            name: block.name,
            startsAt: start,
            endsAt: start + newSpan * 60_000,
            payload: planPayload(block.plan, { roundOverrides: overrides }),
        };
    }

    function save(): void {
        const changes = Object.entries(pending.value);
        pending.value = {};

        for (const [stageId, change] of changes) {
            // `async` so the saves of several blocks do not cancel each other.
            router.put(planRoute(stageId).url, change.payload, {
                preserveScroll: true,
                async: true,
            });
        }
    }

    function discard(): void {
        pending.value = {};
    }

    return { pending, move, resize, save, discard };
}
