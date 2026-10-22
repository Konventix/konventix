import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import type { ComputedRef, Ref } from 'vue';
import { contentBbox } from './geometry';
import { readLastView, writeLastView } from './planViewMemory';
import type { PlanViewParams } from './planViewParams';
import {
    mergePlanViewSearch,
    namesAView,
    parsePlanViewParams,
} from './planViewParams';
import type { SeatOverlay } from './seatOverlays';
import type { Orientation, View } from './transform';
import { IDENTITY_ORIENTATION, orientationOf } from './transform';
import type { PlanFrame } from './viewpoints';
import {
    defaultView,
    sameView,
    viewForPreset,
    viewForStation,
} from './viewpoints';

type Plan = Konventix.Resources.Data.PlanViewData;
type Station = Konventix.Resources.Data.StationData;
type Preset = Konventix.Resources.Data.PlanViewPresetData;

/** Where the current view came from, when it still is what that produces. */
export type ViewpointRef = { kind: 'station' | 'preset'; id: string };

/** Quiet time before a change reaches the address bar and the device's storage. */
export const VIEW_SYNC_DELAY_MS = 250;

export type PlanViewState = {
    planId: Ref<string | null>;
    plan: ComputedRef<Plan | null>;
    orientation: Ref<Orientation>;
    /** `null`: the default view of the plan, fitted whole. */
    sceneView: Ref<View | null>;
    viewpoint: Ref<ViewpointRef | null>;
    /** What the seats say (F3d, D-RES-05): kept with the view, in the URL and on the device. */
    overlay: Ref<SeatOverlay>;
    /** The viewpoint's station or saved view, when it is one that is still there. */
    viewpointStation: ComputedRef<Station | null>;
    viewpointPreset: ComputedRef<Preset | null>;
    /** The view is the plan's own orientation, whole: nothing was chosen or moved. */
    isDefault: ComputedRef<boolean>;
    /** Where the page stands, as it goes in a URL or a device's storage. */
    params: ComputedRef<PlanViewParams>;
    /** `params` as a query string, for a link to the same view elsewhere (the beamer page). */
    search: ComputedRef<string>;
    choosePlan: (id: string) => void;
    chooseViewpoint: (next: ViewpointRef | null) => void;
    /** Stand on a saved view that was just created: it is what is on screen already. */
    adoptPreset: (id: string) => void;
    chooseOverlay: (next: SeatOverlay) => void;
};

export type PlanViewStateOptions = {
    eventId: string;
    plans: () => Plan[];
    stations: () => Station[];
    presets: () => Preset[];
    /** The plan the server opened on — the first one, or the one `?plan=` named. */
    selectedPlanId: string | null;
    /** The page's query string as it arrived (the Inertia page `url`'s), the same on the server and in the browser. */
    initialSearch: string;
    /**
     * Where the plan view is embedded (F3c): a place that is not the plan
     * view's own page. It keeps the view in its own device-memory key and
     * leaves the address bar alone — the page's URL belongs to the page that
     * hosts it (a search, a ticket). The plan view's own page names none.
     */
    surface?: string;
};

/**
 * The state of the organiser's plan view (D-RES-02/03/04): which plan, the
 * orientation, the pan and zoom, and the viewpoint — a station or a saved
 * view — the view still is. It lives in the URL and, per device, in
 * `localStorage`:
 *
 * - **Setup** reads the URL the page arrived with (`initialSearch`), on the
 *   server as in the browser, so the first paint is already the linked view.
 * - **`onMounted`** — never earlier, the server has no storage — restores the
 *   device's last view of the event when the URL names nothing at all (a bare
 *   link from the nav, the plan list or the event desk), then starts keeping
 *   URL and device in step: a quiet quarter second after the last change, the
 *   address bar is rewritten with `history.replaceState` (no visit, no
 *   reload, the page's other parameters kept) and the device remembers it,
 *   if functional storage is allowed (`planViewMemory.ts`).
 *
 * A viewpoint is a label on the numbers, not a second source of truth: the
 * URL always carries the orientation and the view, and `preset`/`station`
 * with them for as long as the view is exactly what that viewpoint produces —
 * a pan or a turn after it drops the label, and a link to a preset deleted
 * since still opens the view it was.
 *
 * An embedding (`surface`, F3c) reads no URL (`initialSearch` is empty), never
 * writes one, and remembers its last view under a key of its own — otherwise
 * it is the same state.
 *
 * Choosing a plan tab fits the new plan whole and keeps the orientation (the
 * organiser's point of view does not change with the floor); stations and
 * saved views belong to one plan, so the label goes.
 *
 * The seat overlay (F3d: nothing, name, team, status) travels with the view —
 * `overlay` in the URL, the same key on the device — but is not part of it
 * geometrically: a viewpoint, a turn or another plan tab keeps it, a saved
 * view does not store it, and it never decides whether the view is the
 * default one.
 */
export function usePlanViewState(options: PlanViewStateOptions): PlanViewState {
    const initial = parsePlanViewParams(options.initialSearch);
    const surface = options.surface ?? null;

    const planId = ref<string | null>(null);
    const orientation = ref<Orientation>(IDENTITY_ORIENTATION);
    const sceneView = ref<View | null>(null);
    const viewpoint = ref<ViewpointRef | null>(null);
    const overlay = ref<SeatOverlay>('none');

    const plan = computed(
        () => options.plans().find((p) => p.id === planId.value) ?? null,
    );
    const frame = computed<PlanFrame>(() => ({
        page: {
            width: plan.value?.widthMm ?? 1,
            height: plan.value?.heightMm ?? 1,
        },
        bbox: plan.value === null ? null : contentBbox(plan.value.document),
    }));

    const stationsOfPlan = computed(() =>
        options.stations().filter((s) => s.planId === planId.value),
    );
    const presetsOfPlan = computed(() =>
        options.presets().filter((p) => p.planId === planId.value),
    );
    const viewpointStation = computed(() =>
        viewpoint.value?.kind === 'station'
            ? (stationsOfPlan.value.find((s) => s.id === viewpoint.value?.id) ??
              null)
            : null,
    );
    const viewpointPreset = computed(() =>
        viewpoint.value?.kind === 'preset'
            ? (presetsOfPlan.value.find((p) => p.id === viewpoint.value?.id) ??
              null)
            : null,
    );

    const isDefault = computed(
        () => orientation.value.quarterTurns === 0 && sceneView.value === null,
    );

    const params = computed<PlanViewParams>(() => ({
        planId: planId.value,
        presetId:
            viewpoint.value?.kind === 'preset' ? viewpoint.value.id : null,
        stationId:
            viewpoint.value?.kind === 'station' ? viewpoint.value.id : null,
        quarterTurns: isDefault.value ? null : orientation.value.quarterTurns,
        view: sceneView.value,
        overlay: overlay.value === 'none' ? null : overlay.value,
    }));
    const search = computed(() => mergePlanViewSearch('', params.value));

    function resolvePlan(wanted: string | null): string | null {
        const plans = options.plans();

        return (
            plans.find((p) => p.id === wanted)?.id ??
            plans.find((p) => p.id === options.selectedPlanId)?.id ??
            plans[0]?.id ??
            null
        );
    }

    /** What the view is with `sceneView` null spelled out, to compare it with a viewpoint's. */
    function shownView(): View {
        return sceneView.value ?? defaultView(frame.value, orientation.value);
    }

    function applies(candidate: ViewpointRef): boolean {
        const expected =
            candidate.kind === 'preset'
                ? presetsOfPlan.value.find((p) => p.id === candidate.id)
                : stationsOfPlan.value.find((s) => s.id === candidate.id);

        if (expected === undefined) {
            return false;
        }

        const wanted =
            candidate.kind === 'preset'
                ? viewForPreset(expected as Preset)
                : viewForStation(
                      expected as Station,
                      frame.value,
                      sceneView.value,
                  );

        return (
            wanted.view !== null &&
            wanted.orientation.quarterTurns ===
                orientation.value.quarterTurns &&
            sameView(wanted.view, shownView())
        );
    }

    function stand(
        state: { orientation: Orientation; view: View | null },
        next: ViewpointRef | null,
    ): void {
        orientation.value = state.orientation;
        // The default view is `null`, as the scene reports it, so the link to
        // "the whole plan from the stage" stays short.
        sceneView.value =
            state.view !== null &&
            sameView(state.view, defaultView(frame.value, state.orientation))
                ? null
                : state.view;
        viewpoint.value = next;
    }

    function chooseViewpoint(next: ViewpointRef | null): void {
        if (next === null) {
            stand({ orientation: IDENTITY_ORIENTATION, view: null }, null);

            return;
        }

        if (next.kind === 'preset') {
            const preset = presetsOfPlan.value.find((p) => p.id === next.id);

            if (preset !== undefined) {
                stand(viewForPreset(preset), next);
            }

            return;
        }

        const station = stationsOfPlan.value.find((s) => s.id === next.id);

        if (station !== undefined) {
            stand(viewForStation(station, frame.value, sceneView.value), next);
        }
    }

    function adoptPreset(id: string): void {
        viewpoint.value = { kind: 'preset', id };
    }

    function chooseOverlay(next: SeatOverlay): void {
        overlay.value = next;
    }

    function choosePlan(id: string): void {
        if (id === planId.value) {
            return;
        }

        planId.value = id;
        viewpoint.value = null;
        sceneView.value = null;
    }

    /** Take `wanted` onto the current plan: its numbers when it has them, else its viewpoint's view, and its overlay. */
    function apply(wanted: PlanViewParams): void {
        overlay.value = wanted.overlay ?? 'none';

        if (wanted.quarterTurns !== null || wanted.view !== null) {
            orientation.value = orientationOf(wanted.quarterTurns ?? 0);
            sceneView.value = wanted.view;

            const label: ViewpointRef | null =
                wanted.presetId !== null
                    ? { kind: 'preset', id: wanted.presetId }
                    : wanted.stationId !== null
                      ? { kind: 'station', id: wanted.stationId }
                      : null;

            viewpoint.value = label !== null && applies(label) ? label : null;

            return;
        }

        if (wanted.presetId !== null) {
            chooseViewpoint({ kind: 'preset', id: wanted.presetId });
        } else if (wanted.stationId !== null) {
            chooseViewpoint({ kind: 'station', id: wanted.stationId });
        }
    }

    planId.value = resolvePlan(initial.planId);
    apply(initial);

    // Moving or turning away from a viewpoint ends it; so does its deletion.
    watch([orientation, sceneView, presetsOfPlan, stationsOfPlan], () => {
        if (viewpoint.value !== null && !applies(viewpoint.value)) {
            viewpoint.value = null;
        }
    });

    let timer: ReturnType<typeof setTimeout> | null = null;
    let live = false;

    function flush(): void {
        timer = null;

        if (!live || typeof window === 'undefined') {
            return;
        }

        if (surface === null) {
            const next = mergePlanViewSearch(
                window.location.search,
                params.value,
            );
            const url = `${window.location.pathname}${next === '' ? '' : `?${next}`}${window.location.hash}`;

            try {
                window.history.replaceState(window.history.state, '', url);
            } catch {
                // A sandboxed frame may refuse; the page works without a link.
            }
        }

        writeLastView(options.eventId, params.value, surface);
    }

    watch(params, () => {
        if (!live) {
            return;
        }

        if (timer !== null) {
            clearTimeout(timer);
        }

        timer = setTimeout(flush, VIEW_SYNC_DELAY_MS);
    });

    onMounted(() => {
        if (initial.planId === null && !namesAView(initial)) {
            const remembered = readLastView(options.eventId, surface);
            const target = options
                .plans()
                .find((p) => p.id === remembered?.planId);

            if (remembered !== null && target !== undefined) {
                planId.value = target.id;
                apply(remembered);
            }
        }

        live = true;
        flush();
    });

    onBeforeUnmount(() => {
        live = false;

        if (timer !== null) {
            clearTimeout(timer);
        }
    });

    return {
        planId,
        plan,
        orientation,
        sceneView,
        viewpoint,
        overlay,
        viewpointStation,
        viewpointPreset,
        isDefault,
        params,
        search,
        choosePlan,
        chooseViewpoint,
        adoptPreset,
        chooseOverlay,
    };
}
