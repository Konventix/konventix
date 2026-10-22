<script setup lang="ts">
import { Head, Link, usePage } from '@inertiajs/vue3';
import { ArrowLeft, Maximize2, Minimize2, Printer } from '@lucide/vue';
import { useFullscreen } from '@vueuse/core';
import { trans } from 'laravel-vue-i18n';
import { computed, onMounted, ref, watch } from 'vue';
import { Button } from '@/components/ui/button';
import { formatDateTime } from '@/lib/datetime';
import { plan as planRoute } from '@/routes/admin/events/seating';
import { occupancy as occupancyRoute } from '@/routes/admin/seating/plans';
import { orientationAnnouncement } from '../../../components/plan/labels';
import PlanOverlayLegend from '../../../components/plan/PlanOverlayLegend.vue';
import PlanOverlaySelect from '../../../components/plan/PlanOverlaySelect.vue';
import PlanScreenShell from '../../../components/plan/PlanScreenShell.vue';
import PlanTabs from '../../../components/plan/PlanTabs.vue';
import PlanViewLegend from '../../../components/plan/PlanViewLegend.vue';
import PlanViewpointSelect from '../../../components/plan/PlanViewpointSelect.vue';
import PlanViewScene from '../../../components/plan/PlanViewScene.vue';
import { usePlanOccupancy } from '../../../components/plan/usePlanOccupancy';
import { usePlanViewState } from '../../../components/plan/usePlanViewState';
import { usePrintSheet } from '../../../components/plan/usePrintSheet';

/**
 * The organiser's plan on a projector and on paper (D-RES-04, D-RES-06): the
 * same plan, orientation and live occupancy as `PlanView`, in a shell with no
 * console around it, the legend large, and a button for the Fullscreen API.
 * The view comes from the URL like the console page's (a beamer link is the
 * console page's link with this page's path), so a tablet on the stage and a
 * projector in the back open the same view.
 *
 * Printing is the browser's: the toolbar and the zoom buttons are
 * `print:hidden`, what stays is the plan's name, the viewpoint, the turn and
 * the time it was printed over the plan itself and its legend, on one
 * landscape page (`usePrintSheet`: `@page`, and the light theme whatever the
 * screen showed). No server-side export.
 *
 * The seat overlay (F3d, D-RES-05) comes with the view: the toolbar's
 * "Show on seats" sets it, the labels are sized to the seats so they read on
 * a projector, and the sheet prints them with the overlay's legend — a label
 * too small for the screen's overview is still printed.
 *
 * Fullscreen is the page's root element, so the toolbar goes with it and
 * stays reachable by keyboard; the browser's own Esc leaves it.
 */
const props = defineProps<{
    view: Konventix.Resources.Data.PlanOrganiserViewData;
}>();

defineOptions({ layout: PlanScreenShell });

const initialSearch = new URL(usePage().url, 'http://localhost').search;

const state = usePlanViewState({
    eventId: props.view.eventId,
    plans: () => props.view.plans,
    stations: () => props.view.stations,
    presets: () => props.view.presets,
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
    props.view.presets.filter((p) => p.planId === planId.value),
);

// --- full screen and print --------------------------------------------------------

const root = ref<HTMLElement | null>(null);
const {
    isSupported: fullscreenSupported,
    isFullscreen,
    toggle: toggleFullscreen,
} = useFullscreen(root);

/**
 * The time the sheet is printed (or last looked at), an ISO instant; set in
 * the browser only. `mounted` gates what only a browser can know — here the
 * Fullscreen API's support, which VueUse answers `true` on the client's first
 * render and `false` on the server's, and a hydration mismatch is the result.
 */
const stampedAt = ref<string | null>(null);
const mounted = ref(false);

function stamp(): void {
    stampedAt.value = new Date().toISOString();
}

usePrintSheet(stamp);
onMounted(() => {
    mounted.value = true;
    stamp();
});

// The stamp follows the occupancy a tab or print shows: every viewpoint change re-stamps.
watch([planId, orientation], stamp);

function printSheet(): void {
    stamp();
    window.print();
}

// --- the sheet's own words -----------------------------------------------------------

const viewpointName = computed(() => {
    if (state.viewpointStation.value) {
        return state.viewpointStation.value.name;
    }

    if (state.viewpointPreset.value) {
        return state.viewpointPreset.value.name;
    }

    return state.isDefault.value
        ? trans('Plan orientation')
        : trans('Own view');
});

const backHref = computed(
    () =>
        planRoute(props.view.eventId, {
            query: Object.fromEntries(new URLSearchParams(state.search.value)),
        }).url,
);
</script>

<template>
    <Head
        :title="
            $t(':name — Beamer and print view', {
                name: plan?.name ?? view.eventName ?? '',
            })
        "
    />

    <div
        ref="root"
        class="flex h-dvh flex-col gap-3 bg-background p-4 print:h-auto print:gap-2 print:p-0"
        data-test="plan-beamer"
    >
        <div
            class="flex flex-wrap items-end gap-3 print:hidden"
            data-test="beamer-toolbar"
        >
            <Button variant="outline" as-child>
                <Link :href="backHref">
                    <ArrowLeft class="size-4" />
                    {{ $t('Plan view') }}
                </Link>
            </Button>
            <PlanViewpointSelect
                v-if="plan"
                :stations="stationsOfPlan"
                :presets="presetsOfPlan"
                :viewpoint="viewpoint"
                :is-default="state.isDefault.value"
                @choose="state.chooseViewpoint"
            />
            <PlanOverlaySelect v-if="plan" v-model="overlay" />
            <Button
                v-if="mounted && fullscreenSupported"
                type="button"
                variant="outline"
                :aria-pressed="isFullscreen"
                data-test="fullscreen"
                @click="toggleFullscreen"
            >
                <Minimize2 v-if="isFullscreen" class="size-4" />
                <Maximize2 v-else class="size-4" />
                {{ isFullscreen ? $t('Exit full screen') : $t('Full screen') }}
            </Button>
            <Button
                v-if="plan"
                type="button"
                variant="outline"
                data-test="print"
                @click="printSheet"
            >
                <Printer class="size-4" />
                {{ $t('Print') }}
            </Button>
        </div>

        <p v-if="!plan" class="text-lg text-text-muted" role="status">
            {{ $t('No seat plan has been published for this event yet.') }}
        </p>

        <template v-else>
            <PlanTabs
                v-if="view.plans.length > 1"
                class="print:hidden"
                :plans="view.plans"
                :model-value="plan.id"
                @update:model-value="state.choosePlan"
            />

            <header
                class="flex flex-wrap items-baseline justify-between gap-x-6 gap-y-1"
            >
                <h1 class="text-2xl font-semibold text-text">
                    {{ plan.name
                    }}<template v-if="plan.floorLabel">
                        · {{ plan.floorLabel }}</template
                    >
                </h1>
                <p class="text-lg text-text-muted" data-test="sheet-line">
                    {{ $t('Viewpoint') }}: {{ viewpointName }} ·
                    {{ orientationAnnouncement(orientation) }}
                    <template v-if="stampedAt">
                        · {{ formatDateTime(stampedAt) }}
                    </template>
                </p>
            </header>

            <p
                v-if="live.failed.value"
                role="status"
                class="text-sm text-warning-contrast print:hidden"
            >
                {{
                    $t(
                        'The live occupancy could not be refreshed. The plan shows the last known state.',
                    )
                }}
            </p>

            <div
                :id="`plan-panel-${plan.id}`"
                role="tabpanel"
                :aria-labelledby="
                    view.plans.length > 1 ? `plan-tab-${plan.id}` : undefined
                "
                class="min-h-0 flex-1 print:h-[148mm] print:flex-none"
            >
                <PlanViewScene
                    v-model:orientation="orientation"
                    v-model:view="sceneView"
                    :plan="plan"
                    :categories="view.categories"
                    :states="live.states.value"
                    :viewpoint-station="state.viewpointStation.value"
                    :selected-place-id="null"
                    :overlay="overlay"
                    :occupancy="live.occupancy.value.places"
                    fill
                />
            </div>

            <PlanViewLegend :categories="view.categories" large />
            <PlanOverlayLegend :overlay="overlay" large />
        </template>
    </div>
</template>
