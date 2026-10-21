import { computed, onMounted, watch } from 'vue';
import { contentBbox } from './geometry';
import {
    highlightBoxes,
    locateBox,
    unionBbox,
    viewRevealing,
} from './highlights';
import type { Bbox } from './transform';
import type { PlanViewState } from './usePlanViewState';

type Plan = Konventix.Resources.Data.PlanViewData;

/**
 * Keeps the places an embedding points at in front of the viewer (F3c,
 * D-RES-04), over the state of the plan view (`usePlanViewState`): the plan
 * that draws them is chosen — the first plan with one of them, unless the
 * current plan has one — and a view that would hide one goes back to the whole
 * plan (`viewRevealing`; the turn stays). It happens on mount, *after* the
 * state's own `onMounted` has restored the device's last view (hooks run in the
 * order they were registered, so call this after `usePlanViewState`), and again
 * whenever the places change — the desk selected somebody else.
 *
 * `boxesOnPlan` are the highlighted places the current plan draws, for the
 * "Zoom to the highlighted seats" button; `zoomToHighlights` moves the scene
 * in on them, grown to a stretch of the plan (`locateBox`).
 */
export function useHighlightedPlaces(options: {
    view: () => { plans: Plan[] };
    state: Pick<
        PlanViewState,
        'plan' | 'orientation' | 'sceneView' | 'choosePlan'
    >;
    highlightedPlaceIds: () => string[];
    zoomTo: (box: Bbox) => void;
}) {
    const { plan, orientation, sceneView } = options.state;

    /** The plan that draws the first of the highlighted places, when there is one. */
    function planOfHighlights(): string | null {
        for (const candidate of options.view().plans) {
            if (
                highlightBoxes(
                    candidate.document,
                    options.highlightedPlaceIds(),
                ).length > 0
            ) {
                return candidate.id;
            }
        }

        return null;
    }

    const boxesOnPlan = computed<Bbox[]>(() =>
        plan.value === null
            ? []
            : highlightBoxes(
                  plan.value.document,
                  options.highlightedPlaceIds(),
              ).map((item) => item.box),
    );

    /** Put the highlighted places in front of the viewer: their plan, and a view that shows them. */
    function showHighlights(): void {
        const holder = planOfHighlights();

        if (holder === null) {
            return;
        }

        if (boxesOnPlan.value.length === 0) {
            options.state.choosePlan(holder);
        }

        const current = plan.value;

        if (current === null) {
            return;
        }

        sceneView.value = viewRevealing(
            sceneView.value,
            orientation.value,
            {
                page: { width: current.widthMm, height: current.heightMm },
                bbox: contentBbox(current.document),
            },
            boxesOnPlan.value,
        );
    }

    function zoomToHighlights(): void {
        const box = unionBbox(boxesOnPlan.value);

        if (box !== null) {
            options.zoomTo(locateBox(box));
        }
    }

    onMounted(showHighlights);
    watch(() => options.highlightedPlaceIds(), showHighlights);

    return { boxesOnPlan, zoomToHighlights };
}
