<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { computed } from 'vue';
import RowGroupNameAdminController from '@/actions/Konventix/Resources/Http/Controllers/Admin/RowGroupNameAdminController';
import RowGroupNameForm from '../RowGroupNameForm.vue';
import { placeLabel } from './labels';
import {
    holderText,
    occupancyStateText,
    seatNotPickedText,
    seatRowText,
} from './placeStates';
import { competitionStatusText } from './seatOverlays';

/**
 * The place the organiser tapped on the plan or chose in the list (D-RES-04):
 * its label, category, state in words and — as far as the viewer's
 * capability allows it, which the server decided when it built the occupancy
 * — who has it, with a link to the registration for a viewer who may open
 * one. A polite live region, so a screen reader hears what a tap opened.
 * Read-only: moving or releasing a seat is the seat assignment's (F3c).
 *
 * Since F3d (D-RES-05) it names the occupant's competitions at the event too:
 * per entry the team, the competition and where it stands — what the team
 * and status overlays shorten onto the seat.
 *
 * A place a row ticket holds (ADR-0090, D-RES-14) reads "Blocked by row ticket",
 * names its row and the buyer's group name, and its occupant only when somebody
 * picked the seat — otherwise "Seat not picked". An organiser with
 * `book-on-behalf` (`seatRow.canEditGroupName`) can edit or clear the group name
 * right here; `saved` tells the host to refresh the occupancy.
 */
type Element = Konventix.Resources.Data.PlanElementData;
type Category = Konventix.Resources.Data.CategoryData;
type OccupancyPlace = Konventix.Resources.Data.PlanOccupancyPlaceData;

const props = defineProps<{
    place: Element | null;
    categories: Category[];
    occupancy: OccupancyPlace | undefined;
}>();

defineEmits<{ close: []; saved: [] }>();

const category = computed(
    () =>
        props.categories.find((c) => c.id === props.place?.resourceTypeId)
            ?.name ?? null,
);
const holder = computed(() => holderText(props.occupancy));
const seatRow = computed(() => seatRowText(props.occupancy));
const notPicked = computed(() => seatNotPickedText(props.occupancy));
const entries = computed(() =>
    props.occupancy?.bookingId
        ? (props.occupancy.competitionEntries ?? [])
        : [],
);
</script>

<template>
    <div role="status" aria-live="polite" data-test="place-details">
        <div
            v-if="place"
            class="flex flex-wrap items-baseline gap-x-4 gap-y-1 rounded-surfaces-inset edge-surfaces border-border bg-surface-raised p-3 text-sm shadow-surfaces-flat"
        >
            <span class="font-semibold text-text">{{ placeLabel(place) }}</span>
            <span v-if="category" class="text-text-muted">{{ category }}</span>
            <span class="text-text">{{
                occupancyStateText(occupancy?.state, occupancy)
            }}</span>
            <span v-if="seatRow" class="text-text" data-test="place-row">{{
                seatRow
            }}</span>
            <span
                v-if="notPicked"
                class="text-text-muted"
                data-test="place-not-picked"
                >{{ notPicked }}</span
            >
            <span v-if="holder" class="text-text" data-test="place-holder">
                <Link
                    v-if="occupancy?.registrationUrl"
                    :href="occupancy.registrationUrl"
                    class="underline underline-offset-4"
                >
                    {{ holder }}
                </Link>
                <template v-else>{{ holder }}</template>
            </span>
            <ul
                v-if="entries.length > 0"
                class="flex basis-full flex-col gap-0.5 text-text"
                :aria-label="$t('Tournaments')"
                data-test="place-entries"
            >
                <li v-for="entry in entries" :key="entry.competitionId">
                    <span class="font-medium">{{
                        entry.teamName ?? $t('Unnamed team')
                    }}</span>
                    <template v-if="entry.competitionName">
                        · {{ entry.competitionName }}</template
                    >
                    · {{ competitionStatusText(entry.status) }}
                </li>
            </ul>
            <div
                v-if="occupancy?.seatRow?.canEditGroupName"
                class="basis-full"
                data-test="place-group-name"
            >
                <RowGroupNameForm
                    :url="
                        RowGroupNameAdminController.update.url(
                            occupancy.seatRow.claimId,
                        )
                    "
                    :group-name="occupancy.seatRow.groupName"
                    :max-length="40"
                    :can-edit="true"
                    scope="plan-place-group"
                    @saved="$emit('saved')"
                />
            </div>
            <div class="ml-auto flex flex-wrap items-center gap-3">
                <slot name="actions" />
                <button
                    type="button"
                    class="inline-flex min-h-11 items-center text-text-muted underline underline-offset-4 hover:text-text"
                    @click="$emit('close')"
                >
                    {{ $t('Close details') }}
                </button>
            </div>
        </div>
    </div>
</template>
