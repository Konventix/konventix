<script setup lang="ts">
import { computed, ref } from 'vue';
import { absoluteBbox } from './geometry';
import { highlightBoxes, ringRadiusMm } from './highlights';
import { placeLabel } from './labels';
import { seatRowTitle } from './placeStates';
import PlanRowOutlines from './PlanRowOutlines.vue';
import PlanSeatLabels from './PlanSeatLabels.vue';
import type { SeatOverlay } from './seatOverlays';
import SeatPlanScene from './SeatPlanScene.vue';
import { STATION_RADIUS_MM } from './stations';
import type { Bbox, Orientation, View } from './transform';

/**
 * The organiser's plan on screen (D-RES-04): `SeatPlanScene` read-only with
 * the turn buttons, drawn by occupancy (a blocked place is unavailable, a
 * held or booked one taken), and — on top of the plan, in plan millimetres —
 * a ring on the station the view looks from and on the place whose details
 * are open. Shared by the console page and the beamer page, which differ in
 * what stands around it. The view, the orientation and the occupancy are the
 * host's (`usePlanViewState`, `usePlanOccupancy`).
 *
 * The rings use the accent token and a non-scaling stroke, so they read at
 * every zoom, and are not the only cue: the details panel and the list name
 * the place, and the viewpoint select names the station.
 *
 * `highlightedPlaceIds` (F3c, D-RES-04) marks the places a desk points at —
 * the guest's seat, a team's seats — with a ring that is never smaller than
 * 18 px on screen (`highlights.ts`) whatever the zoom, so one seat in a whole
 * hall can be found. An id the plan does not draw is ignored; the caller says
 * the places in words as well.
 *
 * `overlay` (F3d, D-RES-05) writes the occupant's name, team or competition
 * status into every occupied seat (`PlanSeatLabels`), from the same
 * `occupancy` the states come from; `none`, or no occupancy, draws nothing.
 *
 * A row ticket's row (ADR-0090, D-RES-14) is drawn blocked — the host hands it
 * `unavailable` — and outlined with its label, "Held" or "Booked" and the
 * buyer's group name as text (`PlanRowOutlines`, only the booked rows). Hovering
 * one of its places says "A-1: Reihe 3 · Row ticket · Clan XY · Anna Beispiel",
 * or "· Seat not picked": the console always shows the group name and the real
 * name, as elsewhere in the console.
 */
type Plan = Konventix.Resources.Data.PlanViewData;
type Category = Konventix.Resources.Data.CategoryData;
type Station = Konventix.Resources.Data.StationData;
type PlaceState = Konventix.Resources.Enums.PlaceState;
type OccupancyPlace = Konventix.Resources.Data.PlanOccupancyPlaceData;
type RowState = Konventix.Resources.Data.SeatRowStateData;

const props = defineProps<{
    plan: Plan;
    categories: Category[];
    states: Record<string, PlaceState>;
    /** The station the view looks from, when one is chosen. */
    viewpointStation: Station | null;
    /** The place whose details are open. */
    selectedPlaceId: string | null;
    /** Fill the parent's height (beamer, print) instead of 60vh. */
    fill?: boolean;
    /** The places a desk or a dialog points at (F3c): ringed, however far out the view is. */
    highlightedPlaceIds?: string[];
    /** What the seats say (F3d): nothing, the name, the team or the competition status. */
    overlay?: SeatOverlay;
    /** Who holds what — the overlay's words; the states alone draw the plan. */
    occupancy?: Record<string, OccupancyPlace>;
}>();

const orientation = defineModel<Orientation>('orientation', { required: true });
const view = defineModel<View | null>('view', { required: true });

defineEmits<{ place: [placeId: string] }>();

const selectedBox = computed(() =>
    props.selectedPlaceId === null
        ? null
        : absoluteBbox(props.plan.document, props.selectedPlaceId),
);

/** The rows a row ticket holds, as the outline draws them: from the places' own data. */
const bookedRows = computed<Record<string, RowState>>(() => {
    const rows: Record<string, RowState> = {};

    for (const entry of Object.values(props.occupancy ?? {})) {
        const row = entry.seatRow;

        if (!row) {
            continue;
        }

        rows[row.id] = {
            state:
                rows[row.id]?.state === 'held' || entry.state === 'held'
                    ? 'held'
                    : 'booked',
            claimId: row.claimId,
            registrationId: null,
            holderName: null,
            holderUsername: null,
            registrationUrl: null,
            groupName: row.groupName,
        };
    }

    return rows;
});

/** Only booked rows are outlined here: a free row is the editor's business. */
const outlineDocument = computed(() => ({
    ...props.plan.document,
    seatRows: props.plan.document.seatRows.filter(
        (row) => bookedRows.value[row.id] !== undefined,
    ),
}));

const titles = computed<Record<string, string>>(() => {
    const out: Record<string, string> = {};

    for (const element of props.plan.document.elements) {
        if (element.kind !== 'place') {
            continue;
        }

        const title = seatRowTitle(
            placeLabel(element),
            props.occupancy?.[element.id],
        );

        if (title !== null) {
            out[element.id] = title;
        }
    }

    return out;
});

const highlights = computed(() =>
    highlightBoxes(props.plan.document, props.highlightedPlaceIds ?? []),
);

function ringOf(box: Bbox): { cx: number; cy: number } {
    return { cx: (box.minX + box.maxX) / 2, cy: (box.minY + box.maxY) / 2 };
}

const sceneRef = ref<InstanceType<typeof SeatPlanScene> | null>(null);

defineExpose({
    /** The pan and zoom on screen right now, default or not — what "save this view" keeps. */
    currentView: (): View | null => sceneRef.value?.currentView() ?? null,
    /** Move the view so `box` fills it — "zoom to the seat" (F3c). */
    fitToBbox: (box: Bbox): void => sceneRef.value?.fitToBbox(box),
});
</script>

<template>
    <SeatPlanScene
        ref="sceneRef"
        v-model:orientation="orientation"
        v-model:view="view"
        :plan="plan"
        :categories="categories"
        :availability="states"
        :titles="titles"
        :description="
            $t(
                'Seating plan :name with the current occupancy. Drag to pan, pinch or scroll to zoom; the buttons turn the view. The list of places below is the keyboard alternative.',
                { name: plan.name },
            )
        "
        rotatable
        show-unavailable
        :fill="fill"
        @place="$emit('place', $event)"
    >
        <template #overlay="{ pxPerUnit, zoom }">
            <PlanRowOutlines
                v-if="Object.keys(bookedRows).length > 0"
                :document="outlineDocument"
                :row-states="bookedRows"
                :selected-row-id="null"
                :orientation="orientation"
                :px-per-unit="pxPerUnit"
                :zoom="zoom"
            />
            <PlanSeatLabels
                v-if="overlay && overlay !== 'none' && occupancy"
                :document="plan.document"
                :occupancy="occupancy"
                :overlay="overlay"
                :orientation="orientation"
                :px-per-unit="pxPerUnit"
                :zoom="zoom"
            />
            <g class="pointer-events-none">
                <circle
                    v-if="viewpointStation"
                    :cx="viewpointStation.xMm"
                    :cy="viewpointStation.yMm"
                    :r="STATION_RADIUS_MM * 1.7"
                    class="fill-none stroke-accent"
                    stroke-width="3"
                    vector-effect="non-scaling-stroke"
                    data-viewpoint-ring
                />
                <rect
                    v-if="selectedBox"
                    :x="selectedBox.minX - 60"
                    :y="selectedBox.minY - 60"
                    :width="selectedBox.maxX - selectedBox.minX + 120"
                    :height="selectedBox.maxY - selectedBox.minY + 120"
                    class="fill-none stroke-accent"
                    stroke-width="3"
                    vector-effect="non-scaling-stroke"
                    data-selected-ring
                />
                <circle
                    v-for="item in highlights"
                    :key="item.id"
                    :cx="ringOf(item.box).cx"
                    :cy="ringOf(item.box).cy"
                    :r="ringRadiusMm(item.box, zoom, pxPerUnit)"
                    class="fill-accent/20 stroke-accent"
                    stroke-width="4"
                    vector-effect="non-scaling-stroke"
                    :data-highlight-ring="item.id"
                />
            </g>
        </template>
    </SeatPlanScene>
</template>
