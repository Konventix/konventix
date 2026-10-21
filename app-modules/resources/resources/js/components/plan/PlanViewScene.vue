<script setup lang="ts">
import { computed, ref } from 'vue';
import { absoluteBbox } from './geometry';
import SeatPlanScene from './SeatPlanScene.vue';
import { STATION_RADIUS_MM } from './stations';
import type { Orientation, View } from './transform';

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
 */
type Plan = Konventix.Resources.Data.PlanViewData;
type Category = Konventix.Resources.Data.CategoryData;
type Station = Konventix.Resources.Data.StationData;
type PlaceState = Konventix.Resources.Enums.PlaceState;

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
}>();

const orientation = defineModel<Orientation>('orientation', { required: true });
const view = defineModel<View | null>('view', { required: true });

defineEmits<{ place: [placeId: string] }>();

const selectedBox = computed(() =>
    props.selectedPlaceId === null
        ? null
        : absoluteBbox(props.plan.document, props.selectedPlaceId),
);

const sceneRef = ref<InstanceType<typeof SeatPlanScene> | null>(null);

defineExpose({
    /** The pan and zoom on screen right now, default or not — what "save this view" keeps. */
    currentView: (): View | null => sceneRef.value?.currentView() ?? null,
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
        <template #overlay>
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
            </g>
        </template>
    </SeatPlanScene>
</template>
