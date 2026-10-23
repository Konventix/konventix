<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { ArrowLeft } from '@lucide/vue';
import { trans, transChoice } from 'laravel-vue-i18n';
import { computed, ref, watch } from 'vue';
import AdmissionSeatController from '@/actions/Konventix/Resources/Http/Controllers/AdmissionSeatController';
import SeatAvailabilityController from '@/actions/Konventix/Resources/Http/Controllers/SeatAvailabilityController';
import { show as showTicket } from '@/routes/admission/tickets';
import { show as showEvent } from '@/routes/event';
import { show as showRegistration } from '@/routes/registration/mine';
import type { Reason } from '../../components/plan/eligibility';
import {
    categoriesHaveFreePlace,
    hintFor,
    reconcileSelection,
    selectWithSwap,
} from '../../components/plan/eligibility';
import {
    assignedByOrganiserMessage,
    categoryFullTitle,
    eventClosedMessage,
    noFreePlacesMessage,
    placeLabel,
    selectionAnnouncement,
} from '../../components/plan/labels';
import PlanTabs from '../../components/plan/PlanTabs.vue';
import SeatPickPanel from '../../components/plan/SeatPickPanel.vue';
import { useAvailabilityPoll } from '../../components/plan/useAvailabilityPoll';

/**
 * Choose your seat (design §7.4). One tab per published plan; each plan's
 * panel (`SeatPickPanel.vue`) holds the SVG scene and — behind the
 * Accessibility toggle — the list view over the same selection, hints in
 * a live region, and a plain form post of `placeIds[]`
 * (`SeatPickForm.vue`) — the Action and the exclusion constraint decide,
 * the page only refuses what it can already see.
 *
 * Availability polls every 15 s (`useAvailabilityPoll.ts`); a selected
 * place somebody else took meanwhile leaves the selection with a spoken
 * hint, so the submit does not fail on something the person could not
 * know. The "category full" banner (`soldOut`, 2026-09-10 review fix,
 * explicit wording #282 2026-09-24) is derived from that same polled map
 * (`categoriesHaveFreePlace`), not a flag computed once at render.
 * `SeatSummarySlot.vue` has no poll of its own and keeps reading the
 * server's `SeatSummaryData.noFreePlaces`; both render the same
 * `categoryFullTitle()`/`noFreePlacesMessage(categoryNames)` so the wording
 * cannot drift.
 *
 * 2026-09-21 bugfix round: a click on another place at the cap swaps
 * (`selectWithSwap`, the oldest selection leaves) instead of refusing;
 * the list of places as buttons is off by default behind the panel's
 * Accessibility toggle. Task 17b of the same round: the heading names the
 * event (`claim.eventName`, projected from Event's contract events) and
 * links it to the landing page when a slug is known.
 *
 * A closed event (`eventClosed`, D-RES-15, ADR-0092) shows the same plan
 * read-only under "This event is over…": no selection, no save, no list, no
 * poll. The Action refuses a post from a bypassed page all the same.
 */
// A bare `type Props = Konventix.Resources.Data.SeatPickerData;` fails the
// SFC compiler's macro type resolver ("Unresolvable type reference"); every
// other page nests a whole Data object as a field instead (e.g.
// `admin/resource-types/Edit.vue`'s `Props.type`). Mirrors `SeatPickerData`.
type Props = {
    registrationId: string;
    claim: Konventix.Resources.Data.SeatClaimData;
    categories: Konventix.Resources.Data.CategoryData[];
    plans: Konventix.Resources.Data.PlanViewData[];
    availability: Konventix.Resources.Data.PlanAvailabilityData;
    currentPlaceIds: string[];
    /** Per-ticket mode (#292 §6.4): one admission, one place. */
    admissionId?: string | null;
    maxPlaces?: number | null;
    /** A row ticket (ADR-0090 §7.1): its row, the plan it lies on, and whether the viewer holds the ticket. */
    rowLabel?: string | null;
    rowPlanId?: string | null;
    mayPick?: boolean;
    /** The event is concluded, archived or cancelled: the plan is shown read-only. */
    eventClosed?: boolean;
};

const props = defineProps<Props>();

/**
 * Per-ticket mode (#292 §6.4): the same picker opened for one admission —
 * a single place, saved to the admission's own route, with the way back
 * leading to its ticket page. Everything else — categories, plans, the poll — is the claim's and
 * unchanged. `maxPlaces` replaces `claim.quantity` as the selection cap.
 */
const perTicket = computed(() => Boolean(props.admissionId));
const maxPlaces = computed(() => props.maxPlaces ?? props.claim.quantity);
/** The claim as the scene and the list see it: the cap is this page's, not the group's. */
const pickerClaim = computed(() => ({
    ...props.claim,
    quantity: maxPlaces.value,
}));

/**
 * Item 1 of the 2026-09-10 fix wave (#278): an `assign`-mode claim is the
 * organiser's to place, not the registrant's — the picker itself must not
 * render, only the explanatory state below. The title, heading and
 * description follow the same branch (re-review fix, #278).
 */
const assignedByOrganiser = computed(
    () => props.claim.seatingMode === 'assign',
);
/** D-RES-15: the event is over; the plan stays on show, nothing can be chosen. */
const closed = computed(() => props.eventClosed === true);
const pageTitle = computed(() =>
    assignedByOrganiser.value || closed.value
        ? trans('Your seat')
        : trans('Choose your seat'),
);
/**
 * A row ticket's ticket (ADR-0090 §7.1, D-RES-12): the seat is picked inside
 * the row, and only by the ticket's holder — the buyer opening another
 * holder's ticket reads why instead of the picker.
 */
const inRow = computed(() => Boolean(props.rowLabel));
const mayPick = computed(() => props.mayPick !== false);
const pageDescription = computed(() =>
    assignedByOrganiser.value
        ? assignedByOrganiserMessage()
        : closed.value
          ? trans(
                'The seat plan of the event. Your own seats are marked. Nothing can be changed any more.',
            )
          : inRow.value
            ? trans(
                  "Pick your seat in :row. The other seats of the row are your group's.",
                  { row: props.rowLabel ?? '' },
              )
            : maxPlaces.value === 1
              ? perTicket.value
                  ? trans('Pick the place this ticket sits on.')
                  : trans(
                        'Pick one place from the categories your registration includes.',
                    )
              : trans(
                    'Pick up to :count places from the categories your registration includes.',
                    { count: String(maxPlaces.value) },
                ),
);

const activePlanId = ref(
    props.rowPlanId && props.plans.some((plan) => plan.id === props.rowPlanId)
        ? props.rowPlanId
        : (props.plans[0]?.id ?? ''),
);
const activePlan = computed(
    () => props.plans.find((plan) => plan.id === activePlanId.value) ?? null,
);

const { availability } = useAvailabilityPoll(
    props.availability.places,
    () =>
        props.admissionId
            ? AdmissionSeatController.availability.url({
                  admission: props.admissionId,
              })
            : SeatAvailabilityController.show.url(props.registrationId),
    !assignedByOrganiser.value && mayPick.value && !closed.value,
);
const selected = ref<string[]>([...props.currentPlaceIds]);
const hint = ref<string | null>(null);

/*
 * A save redirects back onto this page (#317) and the form keeps the
 * component mounted, so the fresh props are taken over here rather than
 * by a remount: the saved places become the selection, and the server's
 * availability — the new place `mine`, the old one free again — replaces
 * the polled map without waiting for the next tick. The selection is only
 * reset when the saved places actually changed, so a refused save keeps
 * what the person had picked next to the error.
 */
watch(
    () => props.currentPlaceIds,
    (ids, previous) => {
        if (
            ids.length === previous.length &&
            ids.every((id) => previous.includes(id))
        ) {
            return;
        }

        selected.value = [...ids];
        hint.value = null;
    },
);
watch(
    () => props.availability,
    (fresh) => {
        availability.value = { ...fresh.places };
    },
);

/** Every place of every published plan, category id and all — the fixed set `categoriesHaveFreePlace` checks the live availability of. */
const placeElements = computed(() =>
    props.plans.flatMap((plan) =>
        plan.document.elements.filter((element) => element.kind === 'place'),
    ),
);

const soldOut = computed(
    () =>
        !closed.value &&
        props.plans.length > 0 &&
        props.claim.state === 'unplaced' &&
        !categoriesHaveFreePlace(
            placeElements.value,
            availability.value,
            props.claim.resourceTypeIds,
        ),
);

const refById = computed(() => {
    const map = new Map<string, string>();

    for (const plan of props.plans) {
        for (const element of plan.document.elements) {
            if (element.kind === 'place') {
                map.set(element.id, placeLabel(element));
            }
        }
    }

    return map;
});

const announcement = computed(() =>
    selectionAnnouncement(
        selected.value.map((id) => refById.value.get(id) ?? id),
        maxPlaces.value,
    ),
);

function onToggle(placeId: string): void {
    hint.value = null;
    selected.value = selectWithSwap(selected.value, placeId, maxPlaces.value);
}

function onHint(reason: Reason): void {
    hint.value = hintFor(reason);
}

watch(availability, (places) => {
    const result = reconcileSelection(selected.value, places);

    if (result.lost.length === 0) {
        return;
    }

    selected.value = result.selected;
    const names = result.lost
        .map((id) => refById.value.get(id) ?? id)
        .join(', ');
    hint.value = transChoice(
        '{1} :names was just taken by somebody else.|[2,*] :names were just taken by somebody else.',
        result.lost.length,
        { names },
    );
});
</script>

<template>
    <Head :title="pageTitle" />

    <div class="mx-auto flex w-full max-w-5xl flex-col gap-6 px-4 py-6">
        <div>
            <Link
                :href="
                    props.admissionId
                        ? showTicket(props.admissionId)
                        : showRegistration(props.registrationId)
                "
                class="mb-4 inline-flex items-center gap-2 text-sm text-text-muted hover:text-text"
            >
                <ArrowLeft class="size-4" />
                {{ perTicket ? $t('Your ticket') : $t('Your registration') }}
            </Link>

            <header class="mb-8 space-y-0.5">
                <h1 class="text-xl font-semibold tracking-tight">
                    {{ pageTitle
                    }}<template v-if="props.claim.eventName">
                        —
                        <Link
                            v-if="props.claim.eventSlug"
                            :href="showEvent(props.claim.eventSlug).url"
                            class="underline-offset-4 hover:underline"
                        >
                            {{ props.claim.eventName }}
                        </Link>
                        <template v-else>{{ props.claim.eventName }}</template>
                    </template>
                </h1>
                <p class="text-sm text-text-muted">{{ pageDescription }}</p>
            </header>
        </div>

        <!-- An `assign`-mode claim is the organiser's to place: no picker at
             all, only the explanatory state (item 1, fix wave #278). -->
        <p
            v-if="assignedByOrganiser"
            role="status"
            class="rounded-surfaces-inset edge-surfaces border-border bg-surface-raised p-4 text-sm text-text-muted shadow-surfaces-flat"
        >
            {{ assignedByOrganiserMessage() }}
        </p>

        <p
            v-else-if="!mayPick && !closed"
            role="status"
            class="rounded-surfaces-inset edge-surfaces border-border bg-surface-raised p-4 text-sm text-text-muted shadow-surfaces-flat"
            data-test="row-holder-only"
        >
            {{
                $t(
                    "The seat of a row ticket is picked by the ticket's holder. Hand the ticket out, or take it yourself, to pick its seat.",
                )
            }}
        </p>

        <template v-else>
            <p
                v-if="closed"
                role="status"
                class="rounded-surfaces-inset edge-surfaces border-border bg-surface-raised p-4 text-sm text-text-muted shadow-surfaces-flat"
                data-test="event-closed"
            >
                {{ eventClosedMessage() }}
            </p>

            <!-- Exactly one of these two banners: `soldOut` requires a published plan. -->
            <p
                v-if="props.plans.length === 0"
                class="text-sm text-text-muted"
                role="status"
            >
                {{
                    $t(
                        'No seat plan has been published for this event yet. Come back later.',
                    )
                }}
            </p>

            <template v-else>
                <div
                    v-if="soldOut"
                    role="status"
                    class="rounded-surfaces-inset edge-surfaces border-warning/40 bg-warning/15 p-4 text-sm text-warning-contrast"
                >
                    <p class="font-medium">{{ categoryFullTitle() }}</p>
                    <p>{{ noFreePlacesMessage(props.claim.categoryNames) }}</p>
                </div>

                <PlanTabs
                    v-if="props.plans.length > 1"
                    v-model="activePlanId"
                    :plans="props.plans"
                />

                <div
                    v-if="activePlan"
                    :id="`plan-panel-${activePlan.id}`"
                    role="tabpanel"
                    :aria-labelledby="
                        props.plans.length > 1
                            ? `plan-tab-${activePlan.id}`
                            : undefined
                    "
                >
                    <SeatPickPanel
                        :plan="activePlan"
                        :categories="props.categories"
                        :claim="pickerClaim"
                        :availability="availability"
                        :selected="selected"
                        :announcement="announcement"
                        :hint="hint"
                        :registration-id="props.registrationId"
                        :admission-id="props.admissionId ?? null"
                        :readonly="closed"
                        @toggle="onToggle"
                        @hint="onHint"
                    />
                </div>
            </template>
        </template>
    </div>
</template>
