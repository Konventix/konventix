<script setup lang="ts">
import { Head, Link, usePage } from '@inertiajs/vue3';
import { MonitorPlay } from '@lucide/vue';
import { trans } from 'laravel-vue-i18n';
import { computed, nextTick, ref, watch } from 'vue';
import AdminPageHeader from '@/components/admin/AdminPageHeader.vue';
import { Button } from '@/components/ui/button';
import { beamer as beamerRoute } from '@/routes/admin/events/seating';
import { occupancy as occupancyRoute } from '@/routes/admin/seating/plans';
import PlanOccupancyList from '../../../components/plan/PlanOccupancyList.vue';
import PlanOverlayLegend from '../../../components/plan/PlanOverlayLegend.vue';
import PlanOverlaySelect from '../../../components/plan/PlanOverlaySelect.vue';
import PlanPlaceDetails from '../../../components/plan/PlanPlaceDetails.vue';
import PlanTabs from '../../../components/plan/PlanTabs.vue';
import PlanViewLegend from '../../../components/plan/PlanViewLegend.vue';
import PlanViewpointSelect from '../../../components/plan/PlanViewpointSelect.vue';
import PlanViewPresetActions from '../../../components/plan/PlanViewPresetActions.vue';
import PlanViewScene from '../../../components/plan/PlanViewScene.vue';
import { usePlanOccupancy } from '../../../components/plan/usePlanOccupancy';
import { usePlanViewState } from '../../../components/plan/usePlanViewState';

/**
 * The organiser's plan view (F3b, D-RES-02/03/04): the event's published plans
 * read-only, with live occupancy, turnable in quarter turns, from a station or
 * a saved view. Open to `view-resources`; moving or releasing a seat stays
 * with the seat assignment (F3c).
 *
 * The seats can say who sits there (F3d, D-RES-05): the name, the team or the
 * competition status, chosen with `PlanOverlaySelect` and kept with the view.
 *
 * The page assembles; the state of the view (plan, turn, pan, zoom,
 * viewpoint, overlay, URL and device memory) is `usePlanViewState`, the poll is
 * `usePlanOccupancy`, saving a view is `usePlanPresets`. The projector and
 * print variant is `PlanBeamer.vue` — a link here that carries the view in
 * the URL.
 */
type Element = Konventix.Resources.Data.PlanElementData;
type Preset = Konventix.Resources.Data.PlanViewPresetData;

const props = defineProps<{
    view: Konventix.Resources.Data.PlanOrganiserViewData;
}>();

const initialSearch = new URL(usePage().url, 'http://localhost').search;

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
    initialSearch,
});
const { planId, plan, orientation, sceneView, viewpoint, overlay } = state;

const live = usePlanOccupancy({
    planId,
    opening: {
        planId: props.view.selectedPlanId,
        occupancy: props.view.occupancy,
    },
    url: (id) => occupancyRoute(id).url,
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
}

async function toggleList(): Promise<void> {
    showList.value = !showList.value;

    if (showList.value) {
        await nextTick();
        listRef.value?.focus();
    }
}

// --- the line under the plan -----------------------------------------------------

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

const beamerHref = computed(
    () =>
        beamerRoute(props.view.eventId, {
            query: Object.fromEntries(new URLSearchParams(state.search.value)),
        }).url,
);
</script>

<template>
    <Head :title="$t(':name — Plan view', { name: view.eventName ?? '' })" />

    <div class="flex flex-col gap-4">
        <AdminPageHeader
            :title="$t('Plan view')"
            :description="view.eventName ?? ''"
        >
            <Button v-if="plan" variant="outline" as-child>
                <Link :href="beamerHref" data-test="beamer-link">
                    <MonitorPlay class="size-4" />
                    {{ $t('Beamer and print view') }}
                </Link>
            </Button>
        </AdminPageHeader>

        <p
            v-if="view.plans.length === 0"
            class="text-sm text-text-muted"
            role="status"
        >
            {{ $t('No seat plan has been published for this event yet.') }}
        </p>

        <template v-else-if="plan">
            <PlanTabs
                v-if="view.plans.length > 1"
                :plans="view.plans"
                :model-value="plan.id"
                @update:model-value="state.choosePlan"
            />

            <div
                :id="`plan-panel-${plan.id}`"
                role="tabpanel"
                :aria-labelledby="
                    view.plans.length > 1 ? `plan-tab-${plan.id}` : undefined
                "
                class="flex flex-col gap-4"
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
                    <Button
                        type="button"
                        variant="outline"
                        class="ml-auto"
                        :aria-pressed="showList"
                        :aria-expanded="showList"
                        aria-controls="plan-view-list"
                        @click="toggleList"
                    >
                        {{ $t('Accessibility') }}
                    </Button>
                </div>

                <PlanViewScene
                    ref="sceneRef"
                    v-model:orientation="orientation"
                    v-model:view="sceneView"
                    :plan="plan"
                    :categories="view.categories"
                    :states="live.states.value"
                    :viewpoint-station="state.viewpointStation.value"
                    :selected-place-id="selectedPlaceId"
                    :overlay="overlay"
                    :occupancy="live.occupancy.value.places"
                    @place="selectPlace"
                />

                <div class="flex flex-col gap-2">
                    <p role="status" class="text-sm text-text-muted">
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

                <PlanViewLegend :categories="view.categories" />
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
                />

                <section
                    v-if="showList"
                    id="plan-view-list"
                    ref="listRef"
                    tabindex="-1"
                    class="flex flex-col gap-3 outline-none"
                    aria-labelledby="plan-view-list-heading"
                >
                    <h2 id="plan-view-list-heading" class="text-lg font-medium">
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
        </template>
    </div>
</template>
