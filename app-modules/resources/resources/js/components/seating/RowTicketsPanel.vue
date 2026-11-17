<script setup lang="ts">
import { trans } from 'laravel-vue-i18n';
import { computed, ref, watch } from 'vue';
import RowGroupNameAdminController from '@/actions/Konventix/Resources/Http/Controllers/Admin/RowGroupNameAdminController';
import PersonName from '@/components/PersonName.vue';
import TextLink from '@/components/TextLink.vue';
import { Button } from '@/components/ui/button';
import EventPlanEmbed from '../plan/EventPlanEmbed.vue';
import RowGroupNameForm from '../RowGroupNameForm.vue';
import PlaceClaimDialog from './PlaceClaimDialog.vue';
import RowMoveDialog from './RowMoveDialog.vue';
import RowSwapDialog from './RowSwapDialog.vue';
import {
    rowTicketFigures,
    rowTicketPicks,
    rowTicketStatusText,
    seatedTickets,
} from './rowTickets';

/**
 * The Row tickets tab of the seat assignment page (ADR-0090, design §7.4,
 * D-RES-12, D-REG-28): one card per row ticket of the event — the row and
 * the group name, the buyer, "6 people · 10 seats", how many picked, where
 * it stands in words (held in a checkout, waiting for approval or a payment,
 * without a row) and every ticket with its holder or "not handed out" and its
 * seat or "—". With `book-on-behalf` the organiser picks or changes a
 * holder's seat inside the row (`PlaceClaimDialog` in row mode), swaps two
 * holders, or moves the whole row (`RowMoveDialog`); the server decides each.
 *
 * With `book-on-behalf` each card also carries the group name field
 * (#615's `RowGroupNameForm` through `SetRowGroupName`'s organiser endpoint):
 * the organiser edits or clears any group name, at any time (D-RES-14).
 *
 * Above the cards sits the organiser's plan (D-RES-04) under its own surface
 * key (`row-tickets`): a tap on a place of a row ticket's row offers "Seat a
 * holder here…", which opens the same row-mode dialog with that place on the
 * first ticket without a seat — the dialog and the server stay the one way a
 * seat is assigned.
 *
 * The cards are a list, the tickets of each a list of their own: the screen
 * reader hears "Ticket 2, Anna Beispiel, A-04" and the buttons name the row
 * they act on — the keyboard path; the plan adds nothing they cannot do.
 * #614's lists of open payments and unpicked holders are tabs of their own
 * beside this one.
 */
type RowTicket = Konventix.Resources.Data.RowTicketData;

const props = defineProps<{
    eventId: string;
    rowTickets: RowTicket[];
    canPlace: boolean;
    canRelease: boolean;
}>();

const seatsOpen = ref(false);
const moveOpen = ref(false);
const swapOpen = ref(false);
const selected = ref<RowTicket | null>(null);
/** The place a tap on the plan chose; none when the dialog came from a card. */
const prefillPlaceId = ref<string | null>(null);
const plan = ref<InstanceType<typeof EventPlanEmbed> | null>(null);

/** The row ticket whose row holds the tapped place, if it can be seated from there. */
function seatableAt(claimId: string | null | undefined): RowTicket | null {
    if (!props.canPlace || !claimId) {
        return null;
    }

    return (
        props.rowTickets.find(
            (ticket) =>
                ticket.claimId === claimId &&
                ticket.seatRowId !== null &&
                ticket.tickets.length > 0,
        ) ?? null
    );
}

function seatHere(ticket: RowTicket, placeId: string): void {
    selected.value = ticket;
    prefillPlaceId.value = placeId;
    seatsOpen.value = true;
}

// The plan shows who sits where: ask again as soon as a dialog is done.
watch([seatsOpen, moveOpen, swapOpen], (open) => {
    if (!open.some(Boolean)) {
        void plan.value?.refreshOccupancy();
    }
});

/** The placement dialog's claim: the tickets with their holders' names. */
const dialogClaim = computed(() =>
    selected.value === null
        ? null
        : {
              id: selected.value.claimId,
              registrantName: titleOf(selected.value),
              quantity: selected.value.seatCount,
              admissions: selected.value.tickets.map((seat) => ({
                  id: seat.admissionId,
                  holderName: seat.holderName,
                  holderUsername: seat.holderUsername,
              })),
          },
);

function titleOf(ticket: RowTicket): string {
    const row = ticket.rowLabel ?? trans('No row');
    const who = ticket.groupName ?? ticket.buyerName;

    return who ? `${row} · ${who}` : row;
}

function openSeats(ticket: RowTicket): void {
    selected.value = ticket;
    prefillPlaceId.value = null;
    seatsOpen.value = true;
}

function openMove(ticket: RowTicket): void {
    selected.value = ticket;
    moveOpen.value = true;
}

function openSwap(ticket: RowTicket): void {
    selected.value = ticket;
    swapOpen.value = true;
}
</script>

<template>
    <div class="flex flex-col gap-4" data-test="row-tickets-panel">
        <p class="text-sm text-text-muted">
            {{
                $t(
                    'Each row ticket holds a whole row. Its holders pick their own seat in the row; here you can change a seat, swap two holders or move the row ticket to another empty row.',
                )
            }}
        </p>

        <p
            v-if="props.rowTickets.length === 0"
            role="status"
            class="text-sm text-text-muted"
        >
            {{ $t('No row tickets for this event yet.') }}
        </p>

        <EventPlanEmbed
            v-else
            ref="plan"
            :event-id="props.eventId"
            surface="row-tickets"
            legend
            list
            compact
        >
            <template #place-actions="{ place, occupancy }">
                <Button
                    v-if="seatableAt(occupancy?.seatRow?.claimId)"
                    type="button"
                    data-test="seat-holder-here"
                    @click="
                        seatHere(
                            seatableAt(occupancy?.seatRow?.claimId)!,
                            place.id,
                        )
                    "
                >
                    {{ $t('Seat a holder here…') }}
                </Button>
            </template>
        </EventPlanEmbed>

        <ul
            v-if="props.rowTickets.length > 0"
            class="flex flex-col gap-4"
            :aria-label="$t('Row tickets')"
        >
            <li
                v-for="ticket in props.rowTickets"
                :key="ticket.claimId"
                class="flex flex-col gap-3 rounded-surfaces edge-surfaces border-border bg-surface-raised p-4 shadow-surfaces-flat"
                data-test="row-ticket"
            >
                <div class="flex flex-wrap items-start justify-between gap-3">
                    <div class="flex min-w-0 flex-col gap-1">
                        <h3 class="text-base font-medium text-text">
                            {{ ticket.rowLabel ?? $t('No row') }}
                            <span
                                v-if="ticket.groupName"
                                class="font-normal text-text-muted"
                            >
                                · {{ ticket.groupName }}</span
                            >
                        </h3>
                        <p class="text-sm text-text-muted">
                            {{ $t('Buyer') }}:
                            <TextLink
                                v-if="ticket.registrationUrl"
                                :href="ticket.registrationUrl"
                                >{{ ticket.buyerName ?? '—' }}</TextLink
                            >
                            <template v-else>{{
                                ticket.buyerName ?? '—'
                            }}</template>
                            <PersonName
                                class="text-text-muted"
                                :username="ticket.buyerUsername"
                            />
                        </p>
                        <p class="text-sm text-text">
                            {{
                                rowTicketFigures(
                                    ticket.people,
                                    ticket.seatCount,
                                )
                            }}<template v-if="ticket.groupsOnly">
                                · {{ $t('Groups only') }}</template
                            ><template v-if="ticket.people > 0">
                                ·
                                {{
                                    rowTicketPicks(ticket.picked, ticket.people)
                                }}</template
                            >
                        </p>
                        <p
                            v-if="rowTicketStatusText(ticket)"
                            class="text-sm text-warning"
                            data-test="row-ticket-status"
                        >
                            {{ rowTicketStatusText(ticket) }}
                        </p>
                    </div>

                    <div v-if="props.canPlace" class="flex flex-wrap gap-2">
                        <Button
                            v-if="ticket.seatRowId && ticket.tickets.length > 0"
                            type="button"
                            variant="outline"
                            size="sm"
                            :aria-label="
                                $t('Change seats in :row', {
                                    row: titleOf(ticket),
                                })
                            "
                            @click="openSeats(ticket)"
                        >
                            {{ $t('Change seats') }}
                        </Button>
                        <Button
                            v-if="seatedTickets(ticket).length >= 2"
                            type="button"
                            variant="outline"
                            size="sm"
                            :aria-label="
                                $t('Swap two seats in :row', {
                                    row: titleOf(ticket),
                                })
                            "
                            @click="openSwap(ticket)"
                        >
                            {{ $t('Swap seats') }}
                        </Button>
                        <Button
                            v-if="ticket.status !== 'held'"
                            type="button"
                            :variant="
                                ticket.status === 'without_row'
                                    ? 'default'
                                    : 'outline'
                            "
                            size="sm"
                            :aria-label="
                                $t('Move :row to another row', {
                                    row: titleOf(ticket),
                                })
                            "
                            data-test="row-ticket-move"
                            @click="openMove(ticket)"
                        >
                            {{ $t('Move row') }}
                        </Button>
                    </div>
                </div>

                <div
                    v-if="props.canPlace && ticket.seatRowId"
                    class="max-w-md"
                    data-test="row-ticket-group-name"
                >
                    <RowGroupNameForm
                        :url="
                            RowGroupNameAdminController.update.url(
                                ticket.claimId,
                            )
                        "
                        :group-name="ticket.groupName"
                        :max-length="40"
                        :can-edit="true"
                        :scope="`row-ticket-${ticket.claimId}`"
                    />
                </div>

                <ul
                    v-if="ticket.tickets.length > 0"
                    class="flex flex-col divide-y divide-border text-sm"
                    :aria-label="
                        $t('Tickets of :row', { row: titleOf(ticket) })
                    "
                >
                    <li
                        v-for="seat in ticket.tickets"
                        :key="seat.admissionId"
                        class="flex flex-wrap gap-x-4 gap-y-1 py-2"
                    >
                        <span class="w-24 font-medium text-text">{{
                            $t('Ticket :number', {
                                number: String(seat.number),
                            })
                        }}</span>
                        <span class="min-w-40 flex-1 text-text">
                            <PersonName
                                :name="seat.holderName"
                                :username="seat.holderUsername"
                                :fallback="$t('Not handed out')"
                            />
                        </span>
                        <span
                            :class="
                                seat.placeRef ? 'text-text' : 'text-text-muted'
                            "
                            >{{ seat.placeRef ?? $t('No seat yet') }}</span
                        >
                    </li>
                </ul>
            </li>
        </ul>

        <PlaceClaimDialog
            v-model:open="seatsOpen"
            :claim="dialogClaim"
            :can-release="props.canRelease"
            :prefill-place-id="prefillPlaceId"
            row-mode
        />
        <RowMoveDialog
            v-model:open="moveOpen"
            :event-id="props.eventId"
            :claim-id="selected?.claimId ?? null"
            :title="selected ? titleOf(selected) : ''"
            :people="selected?.people ?? 0"
        />
        <RowSwapDialog
            v-model:open="swapOpen"
            :ticket="selected"
            :title="selected ? titleOf(selected) : ''"
        />
    </div>
</template>
