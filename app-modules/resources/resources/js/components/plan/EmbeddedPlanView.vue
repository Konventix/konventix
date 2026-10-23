<script setup lang="ts">
import { trans } from 'laravel-vue-i18n';
import { computed, nextTick, ref, watch } from 'vue';
import { Button } from '@/components/ui/button';
import { occupancy as occupancyRoute } from '@/routes/admin/seating/plans';
import PlanOccupancyList from './PlanOccupancyList.vue';
import PlanOverlayLegend from './PlanOverlayLegend.vue';
import PlanOverlaySelect from './PlanOverlaySelect.vue';
import PlanPlaceDetails from './PlanPlaceDetails.vue';
import PlanTabs from './PlanTabs.vue';
import PlanViewLegend from './PlanViewLegend.vue';
import PlanViewpointSelect from './PlanViewpointSelect.vue';
import PlanViewPresetActions from './PlanViewPresetActions.vue';
import PlanViewScene from './PlanViewScene.vue';
import { useHighlightedPlaces } from './useHighlightedPlaces';
import { usePlanOccupancy } from './usePlanOccupancy';
import { usePlanViewState } from './usePlanViewState';

/**
 * The organiser's plan view where the organiser works (F3c, D-RES-04): the
 * seat assignment's plan and the check-in desks' seat locator. The same parts
 * as the plan view page — `usePlanViewState` (plan, turn, pan, zoom,
 * viewpoint), `PlanViewScene`, the viewpoint select and the saved views, the
 * occupancy poll — in a smaller frame, read-only, with a few differences that
 * make it an embedding:
 *
 * - **The page's URL is not touched** and the last view is remembered under a
 *   key of this `surface` (`usePlanViewState`'s `surface`), so a desk's turn
 *   or zoom never moves the organiser's page, and a zoomed-in view of another
 *   page never hides the seat a desk was asked about.
 * - **`highlightedPlaceIds`** are ringed on the plan, and the view keeps them
 *   in sight: on mount, and whenever the places change, the plan that holds
 *   them is chosen, and a view that would hide one goes back to the whole plan
 *   (`viewRevealing`; the turn stays). "Zoom to the highlighted seats" moves
 *   in on them.
 * - **A tap on a place** opens its details like the page does; what a host
 *   adds there (the seat assignment's "assign to") goes in the `place-actions`
 *   slot, which is told the place and its occupancy.
 * - **Polling is the host's choice** (`poll`): the seat assignment polls like
 *   the page, a desk looks once.
 * - **The seat overlay** (F3d, D-RES-05) is the page's: name, team or status
 *   on the seats, chosen here and remembered with this surface's view.
 *
 * Mounted once the plan data is in (`EventPlanEmbed`): the state reads the
 * plans in setup.
 */
type Element = Konventix.Resources.Data.PlanElementData;
type Occupancy = Konventix.Resources.Data.PlanOccupancyPlaceData;
type Preset = Konventix.Resources.Data.PlanViewPresetData;

const props = withDefaults(
    defineProps<{
        view: Konventix.Resources.Data.PlanOrganiserViewData;
        /** The embedding, as a device-memory key (`assign`, `admission-desk`, …). */
        surface: string;
        highlightedPlaceIds?: string[];
        poll?: boolean;
        /** Offer "Save this view" (the seat assignment; a desk only picks from the saved ones). */
        presetActions?: boolean;
        legend?: boolean;
        /** The keyboard alternative to the map: every place as a button. */
        list?: boolean;
        /** A shorter plan, for a panel beside other work. */
        compact?: boolean;
    }>(),
    {
        highlightedPlaceIds: () => [],
        poll: true,
        presetActions: false,
        legend: false,
        list: false,
        compact: false,
    },
);

const emit = defineEmits<{ place: [placeId: string] }>();

defineSlots<{
    'place-actions'?: (props: {
        place: Element;
        occupancy: Occupancy | undefined;
    }) => unknown;
}>();

const presets = ref<Preset[]>(props.view.presets);

watch(
    () => props.view.presets,
    (fresh) => {
        presets.value = fresh;
    },
);

const state = usePlanViewState({
    eventId: props.view.eventId,
    plans: () => props.view.plans,
    stations: () => props.view.stations,
    presets: () => presets.value,
    selectedPlanId: props.view.selectedPlanId,
    initialSearch: '',
    surface: props.surface,
});
const { planId, plan, orientation, sceneView, viewpoint, overlay } = state;

const live = usePlanOccupancy({
    planId,
    opening: {
        planId: props.view.selectedPlanId,
        occupancy: props.view.occupancy,
    },
    url: (id) => occupancyRoute(id).url,
    poll: props.poll,
});

const stationsOfPlan = computed(() =>
    props.view.stations.filter((s) => s.planId === planId.value),
);
const presetsOfPlan = computed(() =>
    presets.value.filter((p) => p.planId === planId.value),
);

const sceneRef = ref<InstanceType<typeof PlanViewScene> | null>(null);
const selectedPlaceId = ref<string | null>(null);
const showList = ref(false);
const listRef = ref<HTMLElement | null>(null);

watch(planId, () => {
    selectedPlaceId.value = null;
});

const selectedPlace = computed<Element | null>(
    () =>
        plan.value?.document.elements.find(
            (e) => e.kind === 'place' && e.id === selectedPlaceId.value,
        ) ?? null,
);

function selectPlace(id: string): void {
    selectedPlaceId.value = id;
    emit('place', id);
}

async function toggleList(): Promise<void> {
    showList.value = !showList.value;

    if (showList.value) {
        await nextTick();
        listRef.value?.focus();
    }
}

const { boxesOnPlan, zoomToHighlights } = useHighlightedPlaces({
    view: () => props.view,
    state,
    highlightedPlaceIds: () => props.highlightedPlaceIds,
    zoomTo: (box) => sceneRef.value?.fitToBbox(box),
});

const viewpointCaption = computed(() => {
    if (state.viewpointStation.value) {
        return trans('Viewing from :name.', {
            name: state.viewpointStation.value.name,
        });
    }

    if (state.viewpointPreset.value) {
        return trans('Saved view :name.', {
            name: state.viewpointPreset.value.name,
        });
    }

    return '';
});

defineExpose({
    /** Ask for the occupancy now — after a placement, say. */
    refreshOccupancy: (): Promise<void> => live.refresh(),
});
</script>

<template>
    <div class="flex flex-col gap-3" data-test="embedded-plan">
        <PlanTabs
            v-if="view.plans.length > 1"
            :plans="view.plans"
            :model-value="plan?.id ?? ''"
            @update:model-value="state.choosePlan"
        />

        <div
            v-if="plan"
            :id="`embedded-plan-panel-${surface}-${plan.id}`"
            role="tabpanel"
            :aria-labelledby="
                view.plans.length > 1 ? `plan-tab-${plan.id}` : undefined
            "
            class="flex flex-col gap-3"
        >
            <div class="flex flex-wrap items-end gap-3">
                <PlanViewpointSelect
                    :stations="stationsOfPlan"
                    :presets="presetsOfPlan"
                    :viewpoint="viewpoint"
                    :is-default="state.isDefault.value"
                    @choose="state.chooseViewpoint"
                />
                <PlanViewPresetActions
                    v-if="presetActions"
                    v-model:presets="presets"
                    :plan-id="plan.id"
                    :quarter-turns="orientation.quarterTurns"
                    :read-view="() => sceneRef?.currentView() ?? null"
                    :station-id="
                        viewpoint?.kind === 'station' ? viewpoint.id : null
                    "
                    :active="state.viewpointPreset.value"
                    :can-manage="view.canManagePresets"
                    @adopt="state.adoptPreset"
                />
                <PlanOverlaySelect v-model="overlay" />
                <div class="ml-auto flex flex-wrap items-center gap-2">
                    <Button
                        v-if="boxesOnPlan.length > 0"
                        type="button"
                        variant="outline"
                        data-test="zoom-to-highlights"
                        @click="zoomToHighlights"
                    >
                        {{ $t('Zoom to the highlighted seats') }}
                    </Button>
                    <Button
                        v-if="list"
                        type="button"
                        variant="outline"
                        :aria-pressed="showList"
                        :aria-expanded="showList"
                        :aria-controls="`embedded-plan-list-${surface}`"
                        @click="toggleList"
                    >
                        {{ $t('Accessibility') }}
                    </Button>
                </div>
            </div>

            <div :class="compact ? 'h-72' : 'h-[55vh] min-h-80'">
                <PlanViewScene
                    ref="sceneRef"
                    v-model:orientation="orientation"
                    v-model:view="sceneView"
                    :plan="plan"
                    :categories="view.categories"
                    :states="live.states.value"
                    :viewpoint-station="state.viewpointStation.value"
                    :selected-place-id="selectedPlaceId"
                    :highlighted-place-ids="highlightedPlaceIds"
                    :overlay="overlay"
                    :occupancy="live.occupancy.value.places"
                    fill
                    @place="selectPlace"
                />
            </div>

            <div class="flex flex-col gap-1">
                <p role="status" class="text-sm text-text-muted empty:hidden">
                    {{ viewpointCaption }}
                </p>
                <p
                    v-if="live.failed.value"
                    role="status"
                    class="text-sm text-warning-contrast"
                >
                    {{
                        $t(
                            'The live occupancy could not be refreshed. The plan shows the last known state.',
                        )
                    }}
                </p>
            </div>

            <PlanViewLegend v-if="legend" :categories="view.categories" />
            <PlanOverlayLegend :overlay="overlay" />

            <PlanPlaceDetails
                :place="selectedPlace"
                :categories="view.categories"
                :occupancy="
                    selectedPlaceId
                        ? live.occupancy.value.places[selectedPlaceId]
                        : undefined
                "
                @close="selectedPlaceId = null"
                @saved="live.refresh()"
            >
                <template v-if="$slots['place-actions']" #actions>
                    <slot
                        v-if="selectedPlace"
                        name="place-actions"
                        :place="selectedPlace"
                        :occupancy="
                            live.occupancy.value.places[selectedPlace.id]
                        "
                    />
                </template>
            </PlanPlaceDetails>

            <section
                v-if="list && showList"
                :id="`embedded-plan-list-${surface}`"
                ref="listRef"
                tabindex="-1"
                class="flex flex-col gap-3 outline-none"
                :aria-labelledby="`embedded-plan-list-heading-${surface}`"
            >
                <h2
                    :id="`embedded-plan-list-heading-${surface}`"
                    class="text-lg font-medium"
                >
                    {{ $t('Places and who holds them') }}
                </h2>
                <PlanOccupancyList
                    :plan="plan"
                    :occupancy="live.occupancy.value.places"
                    :selected-id="selectedPlaceId"
                    :overlay="overlay"
                    @select="selectPlace"
                />
            </section>
        </div>
    </div>
</template>
