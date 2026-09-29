import { router } from '@inertiajs/vue3';
import { ref } from 'vue';
import { useUnsavedChanges } from '@/composables/useUnsavedChanges';
import { plan as planRoute } from '@/routes/admin/competition-stages';
import type { AxisRange } from './boardAxis';
import type { Pending } from './pendingPlan';
import {
    changedStagePayloads,
    discardAll,
    pendingFromMove,
    pendingFromResize,
} from './pendingPlan';

export type { Pending } from './pendingPlan';

type Block = Konventix.Competition.Data.BoardBlockData;

/**
 * A drag is a pending change, not a write per pixel (board design §7.3,
 * ADR-0038): the page lists what would change, with Save and Discard, and
 * the unsaved-changes guard holds navigation until one of them is pressed.
 * The bookkeeping itself lives in `pendingPlan.ts` as plain functions.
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
        pending.value[block.stageId] = pendingFromMove(
            block,
            deltaPx,
            range,
            width,
        );
    }

    function resize(
        block: Block,
        deltaPx: number,
        range: AxisRange,
        width: number,
    ): void {
        pending.value[block.stageId] = pendingFromResize(
            block,
            deltaPx,
            range,
            width,
        );
    }

    function save(): void {
        const changes = changedStagePayloads(pending.value);
        pending.value = discardAll();

        for (const [stageId, payload] of changes) {
            // `async` so the saves of several blocks do not cancel each other.
            router.put(planRoute(stageId).url, payload, {
                preserveScroll: true,
                async: true,
            });
        }
    }

    function discard(): void {
        pending.value = discardAll();
    }

    return { pending, move, resize, save, discard };
}
