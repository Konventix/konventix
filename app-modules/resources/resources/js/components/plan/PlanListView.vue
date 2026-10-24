<script setup lang="ts">
import { computed } from 'vue';
import type { Reason } from './eligibility';
import {
    hintFor,
    isSelectable,
    placeReason,
    readOnlyReason,
    stateText,
} from './eligibility';
import { planTree } from './geometry';
import { placeLabel } from './labels';
import type { InspectAnchor } from './usePlaceKeyboard';

/**
 * The same choice as the scene, as buttons (design §7.4; ADR-0055): zone
 * → group → place, `aria-pressed` for the selection, `aria-disabled`
 * rather than `disabled` so an ineligible place still explains itself on
 * activation instead of being skipped by the tab order. Every place the
 * scene renders is here, with its state as text.
 *
 * Without a `claim` nobody is choosing (the public seat plan, D-RES-07), so
 * the same tree is a read-only list: each place a plain list item with its
 * label, its state and its category as text — no button, because nothing
 * happens on activation and a control that does nothing is noise for a
 * screen reader and the tab order. The viewer's own place reads "Yours".
 *
 * `names` (ADR-0089) says who is on a place when that person agreed to be
 * named: their handle, a link to their profile where the viewer may open it —
 * `profileUrl` is the host's to resolve (the public block puts the signed-in
 * viewer's own links there, D-RES-19). Nothing else of them is ever here.
 *
 * `inspectable` (D-RES-16, ADR-0093) turns each place's label into a button that
 * emits `inspect` with the place and the button — the keyboard path to the public
 * plan's seat card. The button's hit area is the whole tile (a stretched
 * pseudo-element); the handle's link stays above it. Without a claim only.
 *
 * `stateTexts` (ADR-0090, D-RES-14) rename the state of the places a row ticket
 * blocks — "Blocked by row ticket · Clan XY" instead of "Unavailable" — by place
 * id; the handle keeps its own line. A place without an entry says what its
 * reason says.
 */
type Plan = Konventix.Resources.Data.PlanViewData;
type Category = Konventix.Resources.Data.CategoryData;
type Claim = Konventix.Resources.Data.SeatClaimData;
type Element = Konventix.Resources.Data.PlanElementData;
type PlaceState = Konventix.Resources.Enums.PlaceState;
type SeatName = Konventix.Resources.Data.PublicSeatNameData;

const props = withDefaults(
    defineProps<{
        plan: Plan;
        categories: Category[];
        claim?: Claim | null;
        availability: Record<string, PlaceState>;
        selectedIds?: string[];
        /** The people on places who agreed to be named, by place id. */
        names?: Record<string, SeatName>;
        /** What the state of a place is called, by place id, where it is more than its reason says (row tickets). */
        stateTexts?: Record<string, string>;
        /** Without a claim: each place's label opens the host's card (the public plan's seat card). */
        inspectable?: boolean;
    }>(),
    {
        claim: null,
        selectedIds: () => [],
        names: () => ({}),
        stateTexts: () => ({}),
        inspectable: false,
    },
);

const emit = defineEmits<{
    toggle: [placeId: string];
    hint: [reason: Reason];
    inspect: [placeId: string, anchor: InspectAnchor | null];
}>();

const tree = computed(() => planTree(props.plan.document));
const categoryName = computed(
    () => new Map(props.categories.map((c) => [c.id, c.name])),
);

function reasonOf(element: Element): Reason {
    if (props.claim === null) {
        return readOnlyReason(element.id, props.availability[element.id]);
    }

    return placeReason({
        placeId: element.id,
        resourceTypeId: element.resourceTypeId,
        state: props.availability[element.id],
        claimTypeIds: props.claim.resourceTypeIds,
        selectedIds: props.selectedIds,
        quantity: props.claim.quantity,
    });
}

function categoryOf(element: Element): string | undefined {
    return element.resourceTypeId
        ? categoryName.value.get(element.resourceTypeId)
        : undefined;
}

function onActivate(element: Element): void {
    const reason = reasonOf(element);

    if (isSelectable(reason)) {
        emit('toggle', element.id);

        return;
    }

    emit('hint', reason);
}

function describe(element: Element): string {
    const reason = reasonOf(element);
    const category = categoryOf(element);

    return [category, stateText(reason), hintFor(reason)]
        .filter(Boolean)
        .join('. ');
}
</script>

<template>
    <div class="flex flex-col gap-6">
        <p v-if="tree.length === 0" class="text-sm text-text-muted">
            {{ $t('This plan has no places yet.') }}
        </p>
        <section
            v-for="zone in tree"
            :key="zone.id || 'loose'"
            class="flex flex-col gap-3"
            :aria-labelledby="`plan-zone-${plan.id}-${zone.id || 'loose'}`"
        >
            <h3
                :id="`plan-zone-${plan.id}-${zone.id || 'loose'}`"
                class="text-base font-medium"
            >
                {{ zone.label }}
            </h3>
            <div
                v-for="group in zone.groups"
                :key="group.id || 'loose'"
                class="flex flex-col gap-2"
            >
                <h4 class="text-sm text-text-muted">{{ group.label }}</h4>
                <ul class="flex flex-wrap gap-2">
                    <li v-for="element in group.places" :key="element.id">
                        <span
                            v-if="claim === null"
                            :data-list-place-id="element.id"
                            :data-state="reasonOf(element)"
                            class="relative inline-flex min-h-11 min-w-11 flex-col items-center justify-center rounded-controls edge-controls px-3 py-1 text-sm"
                            :class="
                                reasonOf(element) === 'mine'
                                    ? 'border-success text-success'
                                    : reasonOf(element) === 'free'
                                      ? 'border-border'
                                      : 'border-border text-text-muted'
                            "
                        >
                            <button
                                v-if="inspectable"
                                type="button"
                                class="rounded-controls font-medium after:absolute after:inset-0 after:rounded-controls after:content-[''] focus-visible:outline-none focus-visible:after:ring-[3px] focus-visible:after:ring-ring/50"
                                aria-haspopup="dialog"
                                :aria-label="
                                    $t('Details of :place', {
                                        place: placeLabel(element),
                                    })
                                "
                                data-list-place-inspect
                                @click="
                                    emit(
                                        'inspect',
                                        element.id,
                                        $event.currentTarget as InspectAnchor,
                                    )
                                "
                            >
                                {{ placeLabel(element) }}
                            </button>
                            <span v-else class="font-medium">{{
                                placeLabel(element)
                            }}</span>
                            <span class="text-xs" data-list-place-state>{{
                                stateTexts[element.id] ??
                                stateText(reasonOf(element))
                            }}</span>
                            <span
                                v-if="categoryOf(element)"
                                class="text-xs text-text-muted"
                                >{{ categoryOf(element) }}</span
                            >
                            <span
                                v-if="names[element.id]"
                                class="text-xs"
                                data-list-place-name
                            >
                                <a
                                    v-if="names[element.id].profileUrl"
                                    :href="
                                        names[element.id].profileUrl ??
                                        undefined
                                    "
                                    class="relative underline underline-offset-2"
                                    >@{{ names[element.id].username }}</a
                                >
                                <template v-else
                                    >@{{ names[element.id].username }}</template
                                >
                            </span>
                        </span>
                        <button
                            v-else
                            type="button"
                            class="inline-flex min-h-11 min-w-11 flex-col items-center justify-center rounded-controls edge-controls px-3 py-1 text-sm shadow-controls-flat aria-disabled:cursor-not-allowed aria-disabled:opacity-60 aria-pressed:border-accent aria-pressed:bg-accent aria-pressed:text-on-accent"
                            :class="
                                reasonOf(element) === 'mine'
                                    ? 'border-success text-success'
                                    : 'border-border'
                            "
                            :aria-pressed="selectedIds.includes(element.id)"
                            :aria-disabled="!isSelectable(reasonOf(element))"
                            :aria-label="`${placeLabel(element)}. ${describe(element)}`"
                            @click="onActivate(element)"
                        >
                            <span class="font-medium">{{
                                placeLabel(element)
                            }}</span>
                            <span class="text-xs">{{
                                stateText(reasonOf(element))
                            }}</span>
                        </button>
                    </li>
                </ul>
            </div>
        </section>
    </div>
</template>
