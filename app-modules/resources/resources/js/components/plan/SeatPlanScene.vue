<script setup lang="ts">
import { useElementSize } from '@vueuse/core';
import { trans } from 'laravel-vue-i18n';
import {
    computed,
    onBeforeUnmount,
    onMounted,
    reactive,
    ref,
    watch,
} from 'vue';
import type { Reason } from './eligibility';
import {
    isSelectable,
    placeReason,
    readOnlyReason,
    stateText,
} from './eligibility';
import {
    absoluteOrigin,
    contentBbox,
    elementIndex,
    hitRadiusWorld,
    hitTestPlaces,
    shapeBbox,
    shapeCenter,
} from './geometry';
import { CONTAINER_LABEL_MM, labelsVisible, placeLabel } from './labels';
import PlanBackdrop from './PlanBackdrop.vue';
import PlanDefs from './PlanDefs.vue';
import PlanPlace from './PlanPlace.vue';
import PlanShape from './PlanShape.vue';
import SceneZoomControls from './SceneZoomControls.vue';
import { STATE_FILL } from './tokens';
import type { Bbox, Orientation, Point, View } from './transform';
import {
    FIT_PADDING,
    IDENTITY_ORIENTATION,
    fitToBbox,
    minZoomFor,
    orientedViewport,
    rotateOrientation,
    worldTransform,
} from './transform';
import { usePlaceKeyboard } from './usePlaceKeyboard';
import type { InspectAnchor } from './usePlaceKeyboard';
import { useScenePointer } from './useScenePointer';
import { sameView } from './viewpoints';

/**
 * The plan as an SVG scene (design §7.4): a fixed viewBox of the plan's
 * size in mm, one world `<g transform>`, pointer pan/pinch/wheel zoom
 * (`useScenePointer.ts`), a static backdrop (`PlanBackdrop.vue`) under the
 * interactive places (`PlanPlace.vue`), and group and fixture labels only
 * above a legibility threshold. The math is transform.ts / geometry.ts;
 * this file wires props and events to it.
 *
 * A tap chooses a place by hit test, not by a listener per place
 * (2026-09-21 bugfix round): the composable takes pointer capture for pan
 * and pinch, which retargets the browser's `click` to the `<svg>`, so the
 * per-place `@click` this replaced never fired. `useScenePointer` reports
 * an undragged primary-button `pointerup` as a world point and
 * `hitTestPlaces` picks the nearest place within the 44 px radius
 * (`hitRadiusWorld`) or under the point — no enlarged invisible hit
 * circles, whose paint order let one seat swallow its neighbours' taps.
 * Hovering a place shows its label as the native `<title>` tooltip.
 *
 * The view can be turned in quarter turns (`orientation`, D-RES-02): a pure
 * view transform folded into the one world transform (transform.ts), with
 * the viewBox swapped for a quarter turn, every label and glyph stood
 * upright again (PlanBackdrop, PlanPlace) and the tap's world point
 * carried back through the inverse, so hit testing is unchanged. The host
 * owns it — `v-model:orientation`, or nothing, for the identity — and
 * `rotatable` adds the turn buttons (SceneZoomControls); the picker and the
 * plan editor pass neither and render exactly as before. A turn keeps pan
 * and zoom: both are the same in viewBox units for all four turns.
 *
 * The organiser's plan view (F3b) drives the scene further: `v-model:view` is
 * the pan and zoom the host wants to keep — in the URL, on the device — and
 * is `null` while the view is the default one (the whole plan fitted), so a
 * link to an untouched view stays bare; a host that sets it moves the scene,
 * and one that sets `null` fits it again. `showUnavailable` draws a blocked
 * place as unavailable instead of free (the editor keeps its look), `fill`
 * lets the scene take the height its parent gives it (beamer, print) instead
 * of `60vh`, `description` (the public plan's too) replaces the picker's
 * description of the image, and `place` reports every tap that hits a place
 * — what the organiser's view opens its details with — besides `toggle` and
 * `hint`.
 *
 * `names` (ADR-0089) are the words to say of the person on a place — the public
 * plan's handles, by place id — added to that place's hover tooltip and
 * accessible name ("A-1: Taken, @berta"). What is drawn on the seat is the
 * host's (`PlanSeatLabels` in the `#overlay` slot); this is the part a screen
 * reader and a small seat reach.
 *
 * `titles` (ADR-0090, D-RES-14) are whole sentences for the places that need more
 * than "state, name": a place a row ticket blocks says "A-1: Blocked by row
 * ticket · Clan XY · @berta" on the public plan and "A-1: Reihe 3 · Row ticket ·
 * Clan XY · Anna Beispiel" in the console. A place with an entry here uses it
 * for its tooltip and accessible name instead of the default.
 *
 * Not the keyboard path, unless the host asks for it (`inspectable`, below):
 * the SVG is an image with a pointer; the list the picker's Accessibility
 * button reveals is the same choice as buttons. Every ineligible place still
 * renders, hatched and with a text state in the list.
 *
 * `readonly` is the public seat plan (D-RES-07): nothing can be chosen, so a
 * tap does nothing and no place looks clickable; a place is what the state
 * map says (`readOnlyReason`, which — unlike the editor's reading — shows a
 * blocked place as unavailable) and its tooltip and accessible name carry
 * that state as words. The description the image announces is the host's
 * (`description`), because "click a place to choose it" would be false.
 * The plan sits in the middle of a content page, so it must not trap the
 * page's scrolling the way the full-screen picker may: the wheel zooms only
 * with Ctrl or Cmd held (the way embedded maps do), and while the plan is
 * unzoomed a finger's vertical swipe scrolls the page (`touch-pan-y`) —
 * once zoomed in, the plan takes every gesture until "Show the whole plan".
 *
 * `inspectable` (with `readonly`; D-RES-16, ADR-0093) is the public plan's
 * seat card: a tap on a place — or Enter or Space on a focused one — emits
 * `inspect` with the place's id and the element to anchor the card to, and
 * still chooses nothing. The places become reachable by keyboard the way a
 * grid is: **one** of them is in the tab order (the roving stop — a plan has
 * up to ~2000 seats, and none of them is worth a tab press), the arrow keys
 * move it to the neighbour on screen (`placeNavigation.ts`, aware of a turned
 * view) and Home and End to the first and last. The image then holds buttons,
 * so its role is a group rather than an image; the focused place is ringed in
 * the scene itself, since an `outline` on an SVG group is not drawn by every
 * browser.
 */
type Plan = Konventix.Resources.Data.PlanViewData;
type Category = Konventix.Resources.Data.CategoryData;
type Claim = Konventix.Resources.Data.SeatClaimData;
type Element = Konventix.Resources.Data.PlanElementData;
type PlaceState = Konventix.Resources.Enums.PlaceState;

// local-type: an element with its computed placement on the sheet, derived in the component
type Placed = { element: Element; origin: Point; center: Point; box: Bbox };
type RenderedPlace = Placed & {
    category: Category | undefined;
    reason: Reason;
};

/**
 * `claim` and `selectedIds` are optional so the same scene serves the
 * console's plan editor (S7), which has no claim and draws its own
 * selection in the `#overlay` slot. With no claim there is no eligibility
 * to compute — the scene then colours a place by the state it was handed
 * (see `reasonFor`). The picker page passes all five.
 */
const props = withDefaults(
    defineProps<{
        plan: Plan;
        categories: Category[];
        availability: Record<string, PlaceState>;
        claim?: Claim | null;
        selectedIds?: string[];
        /** Offer the turn buttons — the organiser's point of view, not the picker or the editor. */
        rotatable?: boolean;
        /** Show only: no tap, no choosing — the public seat plan (D-RES-07). */
        readonly?: boolean;
        /** With `readonly`: a tap or Enter on a place emits `inspect` (the seat card, D-RES-16) and the places are keyboard-reachable. */
        inspectable?: boolean;
        /** What the image announces; the host's, once it is not a picker (the public plan, the organiser's view). */
        description?: string | null;
        /** Draw a blocked place as unavailable (hatched, muted) rather than free, when there is no claim. */
        showUnavailable?: boolean;
        /** Take the height of the parent instead of 60vh. */
        fill?: boolean;
        /** Who is on a place, in words, by place id (the public plan's handles): part of its tooltip and accessible name. */
        names?: Record<string, string>;
        /** The whole tooltip and accessible name of a place, by place id, where the default state-and-name sentence is not enough (row tickets). */
        titles?: Record<string, string>;
    }>(),
    {
        claim: null,
        selectedIds: () => [],
        rotatable: false,
        readonly: false,
        inspectable: false,
        description: null,
        showUnavailable: false,
        fill: false,
        names: () => ({}),
        titles: () => ({}),
    },
);

const orientation = defineModel<Orientation>('orientation', {
    default: () => IDENTITY_ORIENTATION,
});

/** Pan and zoom to keep; `null` is the default view, the whole plan fitted. */
const viewModel = defineModel<View | null>('view', { default: null });

const emit = defineEmits<{
    toggle: [placeId: string];
    hint: [reason: Reason];
    place: [placeId: string];
    inspect: [placeId: string, anchor: InspectAnchor | null];
}>();

const svgRef = ref<SVGSVGElement | null>(null);
const { width: clientWidth, height: clientHeight } = useElementSize(svgRef);

/** The plan's page in plan orientation, in mm. */
const page = computed(() => ({
    width: props.plan.widthMm,
    height: props.plan.heightMm,
}));

/** The viewBox actually rendered: the page, with width and height swapped for a quarter turn. */
const viewport = computed(() =>
    orientedViewport(page.value, orientation.value),
);

/** Screen pixels per viewBox unit under `preserveAspectRatio="xMidYMid meet"`. */
const pxPerUnit = computed(() => {
    if (!clientWidth.value || !clientHeight.value) {
        return 0;
    }

    return Math.min(
        clientWidth.value / viewport.value.width,
        clientHeight.value / viewport.value.height,
    );
});

const index = computed(() => elementIndex(props.plan.document));
const bbox = computed(() => contentBbox(props.plan.document));
const minZoom = computed(() =>
    minZoomFor(bbox.value, viewport.value, FIT_PADDING, orientation.value),
);

function initialView(): View {
    const box = bbox.value ?? {
        minX: 0,
        minY: 0,
        maxX: page.value.width,
        maxY: page.value.height,
    };

    return fitToBbox(box, viewport.value, {
        minZoom: minZoom.value,
        orientation: orientation.value,
    });
}

const view = reactive<View>(viewModel.value ?? initialView());

/** The host's view, or the whole plan fitted when it has none. */
function wantedView(): View {
    return viewModel.value ?? initialView();
}

watch(
    () => props.plan.id,
    () => Object.assign(view, wantedView()),
);

watch(viewModel, () => {
    const wanted = wantedView();

    if (!sameView(wanted, view)) {
        Object.assign(view, wanted);
    }
});

watch(
    () => [view.panX, view.panY, view.zoom],
    () => {
        const next = sameView(view, initialView()) ? null : { ...view };

        if (!sameView(next, viewModel.value)) {
            viewModel.value = next;
        }
    },
);

const {
    onPointerDown,
    onPointerMove,
    onPointerUp,
    onWheel,
    zoomStep,
    svgPoint,
} = useScenePointer(
    svgRef,
    view,
    viewport,
    orientation,
    minZoom,
    pxPerUnit,
    onTap,
);

const transform = computed(() =>
    worldTransform(view, viewport.value, orientation.value),
);
const showLabels = computed(() =>
    labelsVisible(view.zoom, pxPerUnit.value, CONTAINER_LABEL_MM),
);
const hitRadius = computed(() => hitRadiusWorld(pxPerUnit.value, view.zoom));
/** Zoomed in past the whole-plan fit: a gesture on the plan is the plan's. */
const zoomedIn = computed(() => view.zoom > minZoom.value * 1.001);
const touchAction = computed(() =>
    props.readonly && !zoomedIn.value ? 'touch-pan-y' : 'touch-none',
);

/**
 * #820: a page scroll that is still running when the pointer slides onto the
 * plan belongs to the page, not to the zoom. Any scroll of the window or of a
 * scrolling container (captured, as `scroll` does not bubble) holds the wheel
 * off for this long after it; Ctrl or Cmd always zooms.
 */
const PAGE_SCROLL_GRACE_MS = 400;
let pageScrolledAt = Number.NEGATIVE_INFINITY;

function notePageScroll(): void {
    pageScrolledAt = performance.now();
}

onMounted(() =>
    window.addEventListener('scroll', notePageScroll, {
        capture: true,
        passive: true,
    }),
);
onBeforeUnmount(() =>
    window.removeEventListener('scroll', notePageScroll, { capture: true }),
);

/** The wheel zooms the plan; a read-only plan in a page leaves the page its scrolling unless Ctrl or Cmd is held. */
function onSceneWheel(event: WheelEvent): void {
    const zoomKey = event.ctrlKey || event.metaKey;

    if (props.readonly && !zoomKey) {
        return;
    }

    if (!zoomKey && performance.now() - pageScrolledAt < PAGE_SCROLL_GRACE_MS) {
        return;
    }

    event.preventDefault();
    onWheel(event);
}
const categoryById = computed(
    () => new Map(props.categories.map((category) => [category.id, category])),
);

/**
 * With a claim the picker's rules decide (eligibility.ts, mirroring
 * `AssignPlacesToRegistration`). Without one — the editor — nothing is
 * ineligible: the state map alone says whether a place is free, held or
 * booked, so the operator sees occupancy without every seat being hatched
 * as "not in your category".
 */
function reasonFor(element: Element): Reason {
    if (props.readonly) {
        return readOnlyReason(element.id, props.availability[element.id]);
    }

    const claim = props.claim;

    if (claim === null) {
        if (props.selectedIds.includes(element.id)) {
            return 'selected';
        }

        switch (props.availability[element.id]) {
            case 'mine':
                return 'mine';
            case 'held':
            case 'booked':
                return 'taken';
            case 'unavailable':
                return props.showUnavailable ? 'unavailable' : 'free';
            default:
                return 'free';
        }
    }

    return placeReason({
        placeId: element.id,
        resourceTypeId: element.resourceTypeId,
        state: props.availability[element.id],
        claimTypeIds: claim.resourceTypeIds,
        selectedIds: props.selectedIds,
        quantity: claim.quantity,
    });
}

const places = computed<RenderedPlace[]>(() =>
    props.plan.document.elements
        .filter((e) => e.kind === 'place')
        .map((element) => {
            const origin = absoluteOrigin(element, index.value);

            return {
                element,
                origin,
                center: shapeCenter(element.shape, origin),
                box: shapeBbox(element.shape, origin),
                category:
                    element.resourceTypeId === null
                        ? undefined
                        : categoryById.value.get(element.resourceTypeId),
                reason: reasonFor(element),
            };
        }),
);

function onTap(point: Point): void {
    if (props.readonly) {
        if (inspecting.value) {
            const hit = hitTestPlaces(places.value, point, hitRadius.value);

            if (hit !== null) {
                emit('inspect', hit.element.id, placeElement(hit.element.id));
            }
        }

        return;
    }

    const item = hitTestPlaces(places.value, point, hitRadius.value);

    if (item === null) {
        return;
    }

    emit('place', item.element.id);

    if (isSelectable(item.reason)) {
        emit('toggle', item.element.id);

        return;
    }

    emit('hint', item.reason);
}

/** Whether the places are buttons that open the host's card (D-RES-16). */
const inspecting = computed(() => props.readonly && props.inspectable);

const {
    tabStop,
    ringItem,
    placeElement,
    onPlaceFocus,
    onPlaceBlur,
    onPlaceKeydown,
} = usePlaceKeyboard({
    svgRef,
    places,
    orientation,
    active: inspecting,
    onInspect: (placeId, anchor) => emit('inspect', placeId, anchor),
});

/** The hover tooltip and accessible name of one place: its label, and with a claim its state. */
function placeTitle(item: RenderedPlace): string {
    const label = placeLabel(item.element);
    const title = props.titles[item.element.id];

    if (title !== undefined) {
        return title;
    }

    if (props.claim === null && !props.readonly) {
        return label;
    }

    const name = props.names[item.element.id];

    return name === undefined
        ? trans(':place: :state', {
              place: label,
              state: stateText(item.reason),
          })
        : trans(':place: :state, :name', {
              place: label,
              state: stateText(item.reason),
              name,
          });
}

function resetView(): void {
    Object.assign(view, initialView());
}

/** One quarter turn: positive clockwise, negative counter-clockwise. */
function turn(quarterTurns: number): void {
    orientation.value = rotateOrientation(orientation.value, quarterTurns);
}

/** Move the view so `box` fills it — the editor's "fit" button and "reveal this element". */
function fitToBboxExposed(box: Bbox): void {
    Object.assign(
        view,
        fitToBbox(box, viewport.value, {
            minZoom: minZoom.value,
            orientation: orientation.value,
        }),
    );
}

/** The pan and zoom on screen right now, default or not — what "save this view" keeps. */
function currentView(): View {
    return { ...view };
}

defineExpose({ svgPoint, fitToBbox: fitToBboxExposed, currentView });
</script>

<template>
    <div
        class="relative overflow-hidden rounded-surfaces edge-surfaces border-border bg-surface-raised shadow-surfaces-flat"
        :class="fill ? 'h-full' : ''"
    >
        <svg
            ref="svgRef"
            :viewBox="`0 0 ${viewport.width} ${viewport.height}`"
            preserveAspectRatio="xMidYMid meet"
            class="block w-full select-none"
            :class="[fill ? 'h-full' : 'h-[60vh]', touchAction]"
            :data-quarter-turns="
                orientation.quarterTurns === 0
                    ? undefined
                    : orientation.quarterTurns
            "
            :role="inspecting ? 'group' : 'img'"
            :aria-label="
                description ??
                $t(
                    'Seating plan :name. Click or tap a place to choose it; drag to pan, pinch or scroll to zoom. The Accessibility button above lists every place as a button for keyboard use.',
                    { name: plan.name },
                )
            "
            @pointerdown="onPointerDown"
            @contextmenu.prevent
            @pointermove="onPointerMove"
            @pointerup="onPointerUp"
            @pointercancel="onPointerUp"
            @wheel="onSceneWheel"
        >
            <PlanDefs :categories="categories" />

            <g :transform="transform">
                <PlanBackdrop
                    :document="plan.document"
                    :show-labels="showLabels"
                    :orientation="orientation"
                />

                <g
                    v-for="item in places"
                    :key="item.element.id"
                    :data-place-id="item.element.id"
                    :data-state="item.reason"
                    :aria-label="placeTitle(item)"
                    :role="inspecting ? 'button' : undefined"
                    :tabindex="
                        inspecting
                            ? item.element.id === tabStop
                                ? 0
                                : -1
                            : undefined
                    "
                    :aria-haspopup="inspecting ? 'dialog' : undefined"
                    :class="
                        readonly
                            ? inspecting
                                ? 'cursor-pointer outline-none'
                                : undefined
                            : isSelectable(item.reason)
                              ? 'cursor-pointer'
                              : 'cursor-not-allowed'
                    "
                    @focus="onPlaceFocus(item, $event)"
                    @blur="onPlaceBlur(item)"
                    @keydown="onPlaceKeydown(item, $event)"
                >
                    <title>{{ placeTitle(item) }}</title>
                    <PlanPlace
                        :element="item.element"
                        :origin="item.origin"
                        :box="item.box"
                        :center="item.center"
                        :category="item.category"
                        :reason="item.reason"
                        :orientation="orientation"
                    />
                </g>

                <PlanShape
                    v-if="ringItem"
                    :shape="ringItem.element.shape"
                    :origin="ringItem.origin"
                    :rotation="ringItem.element.rotation"
                    fill="none"
                    :stroke="STATE_FILL.focusRing"
                    :stroke-width="90"
                    class="pointer-events-none"
                    data-focus-ring
                />

                <!--
                    Anything a host draws on top of the plan — the editor's
                    selection rings, drag ghosts and marquee (S7). It sits
                    inside the world transform, so its children are written
                    in plan millimetres like every other element, and it is
                    last so it paints over the places. It is handed the scene's
                    scale — screen pixels per plan millimetre is
                    `pxPerUnit * zoom` — for marks that must stay findable
                    at any zoom (the check-in desks' highlights, F3c).
                -->
                <slot
                    name="overlay"
                    :px-per-unit="pxPerUnit"
                    :zoom="view.zoom"
                />
            </g>
        </svg>

        <SceneZoomControls
            :rotatable="rotatable"
            :orientation="orientation"
            @zoom-in="zoomStep(1.25)"
            @zoom-out="zoomStep(0.8)"
            @reset="resetView"
            @rotate-left="turn(-1)"
            @rotate-right="turn(1)"
            @reset-rotation="orientation = IDENTITY_ORIENTATION"
        />
    </div>
</template>
