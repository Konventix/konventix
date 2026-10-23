<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { Armchair, Rows3 } from '@lucide/vue';
import { computed } from 'vue';
import AdmissionSeatController from '@/actions/Konventix/Resources/Http/Controllers/AdmissionSeatController';
import SeatPickController from '@/actions/Konventix/Resources/Http/Controllers/SeatPickController';
import { formatDate } from '@/lib/datetime';
import {
    assignedByOrganiserMessage,
    categoryFullTitle,
    eventClosedMessage,
    noFreePlacesMessage,
} from './plan/labels';
import { rowTicketFigures, rowTicketPicks } from './seating/rowTickets';

/**
 * Resources' contribution to Registration's account page, registered by
 * `ResourcesServiceProvider::registerSlots()` on `registration.mine.show`:
 * the chosen places, or the way to choose them. `summary` is null for a
 * registration without a seat claim — the common case, not an error — and
 * then this renders nothing rather than a "Seat" heading over a ticket
 * that includes none.
 *
 * `summary.noFreePlaces` (2026-09-10 batch amendment) reuses
 * `categoryFullTitle()`/`noFreePlacesMessage(summary.categoryNames)`, the
 * same text `Pick.vue` shows in its own banner — one pair of functions, so
 * the two pages never word "category full" any differently for the same
 * claim (#282, 2026-09-24: the state now names the claim's categories
 * instead of a generic sentence). It only replaces the "choose your seat"
 * copy while the claim is still unplaced: once a place is held, a claim
 * that could no longer be re-picked still has its own seat, which is not
 * the sold-out situation this is about.
 *
 * `summary.seatingMode` (item 1 of the 2026-09-10 fix wave, #278): an
 * `assign` claim is the organiser's to place, so this offers no link into
 * the picker at all — only `assignedByOrganiserMessage()`, the same
 * text `Pick.vue` shows for the same reason.
 *
 * The link is Wayfinder's `SeatPickController.show`, never a URL carried
 * in the props.
 *
 * A row ticket (`summary.row`, ADR-0090 design §7.4) gets the row card
 * instead of the seat block: the row's label and seats, the people, the
 * group name and "Change row" (the same route, which renders the row switch
 * for a row ticket) while the buyer may switch. Its tickets are listed below
 * as usual, but a seat in the row is picked by the ticket's holder alone
 * (D-RES-12): the buyer gets "Choose seat" only for a ticket they hold.
 *
 * A closed event (`summary.eventClosed`, D-RES-15, ADR-0092) keeps the list of
 * places but offers no link into a picker and no "Change row": the section
 * says the event is over instead. The server refuses the posts all the same.
 */
type Summary = Konventix.Resources.Data.SeatSummaryData;

const props = defineProps<{
    summary: Summary | null;
}>();

const closed = computed(() => props.summary?.eventClosed === true);
</script>

<template>
    <section
        v-if="props.summary"
        class="flex flex-col gap-3"
        aria-labelledby="registration-seat"
    >
        <h2 id="registration-seat" class="text-lg font-medium">
            {{
                props.summary.row
                    ? $t('Row ticket')
                    : props.summary.quantity === 1
                      ? $t('Seat')
                      : $t('Seats')
            }}
        </h2>

        <p
            v-if="closed"
            role="status"
            class="text-sm text-text-muted"
            data-test="event-closed"
        >
            {{ eventClosedMessage() }}
        </p>

        <div
            v-if="props.summary.row"
            class="flex flex-wrap items-center gap-x-4 gap-y-2 rounded-surfaces edge-surfaces border-border bg-surface-raised p-4 shadow-surfaces-flat"
            data-test="row-card"
        >
            <div class="flex min-w-0 flex-col gap-1">
                <p class="text-sm font-medium text-text">
                    {{ props.summary.row.label ?? $t('No row yet') }}
                    <span
                        v-if="props.summary.row.groupName"
                        class="font-normal text-text-muted"
                    >
                        · {{ props.summary.row.groupName }}</span
                    >
                </p>
                <p class="text-sm text-text-muted">
                    {{
                        rowTicketFigures(
                            props.summary.row.people,
                            props.summary.row.seatCount,
                        )
                    }}<template v-if="props.summary.row.people > 0">
                        ·
                        {{
                            rowTicketPicks(
                                props.summary.row.picked,
                                props.summary.row.people,
                            )
                        }}</template
                    >
                </p>
                <p
                    v-if="props.summary.row.people === 0"
                    class="text-sm text-text-muted"
                    role="status"
                >
                    {{
                        $t(
                            'Your tickets are issued once the registration is confirmed; then each holder picks a seat in the row.',
                        )
                    }}
                </p>
            </div>
            <span class="flex-1" />
            <Link
                v-if="props.summary.row.mayChange"
                :href="SeatPickController.show(props.summary.registrationId)"
                class="inline-flex min-h-11 items-center gap-2 rounded-controls edge-controls border-border px-4 py-2 text-sm font-medium shadow-controls-flat hover:bg-subtle"
            >
                <Rows3 class="size-4" />
                {{ $t('Change row') }}
            </Link>
        </div>

        <!-- Set by the orga's move/placement, cleared by the registrant's own
             pick (#279). A claim the orga released down to no seat reads
             "released", not "changed" (#482). -->
        <p
            v-if="props.summary.operatorChangedAt"
            class="text-sm text-text-muted"
            role="status"
        >
            {{
                props.summary.claimState === 'unplaced'
                    ? $t('The orga released your seat on :date.', {
                          date: formatDate(props.summary.operatorChangedAt),
                      })
                    : $t('The orga changed your seat on :date.', {
                          date: formatDate(props.summary.operatorChangedAt),
                      })
            }}
        </p>

        <!-- Per ticket (#292 §6.4): when the registration has admissions,
             each one seats itself from its own ticket page; the
             registration-level picker stays only for a claim with none. -->
        <ul
            v-if="props.summary.admissions.length > 0"
            class="flex flex-col divide-y divide-border rounded-surfaces edge-surfaces border-border bg-surface-raised shadow-surfaces-flat"
            :aria-label="$t('Seats per ticket')"
        >
            <li
                v-for="row in props.summary.admissions"
                :key="row.admissionId"
                class="flex flex-wrap items-center gap-x-4 gap-y-2 p-4"
            >
                <span class="text-sm font-medium text-text">
                    {{ $t('Ticket :number', { number: String(row.number) }) }}
                </span>
                <span
                    v-if="row.placeRef"
                    class="rounded-controls-pill edge-controls-flat bg-success/15 px-3 py-1 text-sm font-medium text-success shadow-controls-flat"
                >
                    {{ row.placeRef }}
                </span>
                <span v-else class="text-sm text-text-muted">
                    {{
                        props.summary.seatingMode === 'assign'
                            ? assignedByOrganiserMessage()
                            : $t('No seat yet')
                    }}
                </span>
                <span class="flex-1" />
                <span
                    v-if="!closed && props.summary.row && !row.heldByViewer"
                    class="text-sm text-text-muted"
                >
                    {{
                        row.isHeld
                            ? $t('Its holder picks the seat')
                            : $t('Hand it out; its holder picks the seat')
                    }}
                </span>
                <Link
                    v-else-if="
                        !closed && props.summary.seatingMode !== 'assign'
                    "
                    :href="
                        AdmissionSeatController.show.url({
                            admission: row.admissionId,
                        })
                    "
                    class="inline-flex min-h-11 items-center gap-2 rounded-controls edge-controls border-border px-4 py-2 text-sm font-medium shadow-controls-flat hover:bg-subtle"
                >
                    <Armchair class="size-4" />
                    {{ row.placeRef ? $t('Change seat') : $t('Choose seat') }}
                </Link>
            </li>
        </ul>

        <div
            v-else-if="!props.summary.row"
            class="flex flex-wrap items-center gap-x-4 gap-y-2 rounded-surfaces edge-surfaces border-border bg-surface-raised p-4 shadow-surfaces-flat"
        >
            <template v-if="props.summary.placeRefs.length > 0">
                <ul
                    class="flex flex-wrap gap-2"
                    :aria-label="$t('Your places')"
                >
                    <li
                        v-for="ref in props.summary.placeRefs"
                        :key="ref"
                        class="rounded-controls-pill edge-controls-flat bg-success/15 px-3 py-1 text-sm font-medium text-success shadow-controls-flat"
                    >
                        {{ ref }}
                    </li>
                </ul>
                <span class="flex-1" />
                <Link
                    v-if="!closed && props.summary.seatingMode !== 'assign'"
                    :href="
                        SeatPickController.show(props.summary.registrationId)
                    "
                    class="inline-flex min-h-11 items-center gap-2 rounded-controls edge-controls border-border px-4 py-2 text-sm font-medium shadow-controls-flat hover:bg-subtle"
                >
                    <Armchair class="size-4" />
                    {{ $t('Change your seat') }}
                </Link>
            </template>

            <template v-else>
                <div
                    v-if="
                        props.summary.seatingMode !== 'assign' &&
                        props.summary.claimState === 'unplaced' &&
                        props.summary.noFreePlaces
                    "
                    role="status"
                    class="text-sm text-text-muted"
                >
                    <p class="font-medium text-text">
                        {{ categoryFullTitle() }}
                    </p>
                    <p>
                        {{ noFreePlacesMessage(props.summary.categoryNames) }}
                    </p>
                </div>
                <p v-else class="text-sm text-text-muted" role="status">
                    {{
                        props.summary.seatingMode === 'assign'
                            ? assignedByOrganiserMessage()
                            : props.summary.claimState === 'unplaced'
                              ? $t('No place chosen yet.')
                              : $t('Your seat is no longer assigned.')
                    }}
                </p>
                <span class="flex-1" />
                <Link
                    v-if="!closed && props.summary.seatingMode !== 'assign'"
                    :href="
                        SeatPickController.show(props.summary.registrationId)
                    "
                    class="inline-flex min-h-11 items-center gap-2 rounded-controls edge-controls-flat bg-accent px-4 py-2 text-sm font-medium text-on-accent shadow-controls-flat hover:bg-accent/90"
                >
                    <Armchair class="size-4" />
                    {{ $t('Choose your seat') }}
                </Link>
            </template>
        </div>
    </section>
</template>
