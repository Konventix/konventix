<script setup lang="ts">
import { Link, router } from '@inertiajs/vue3';
import { Armchair, X } from '@lucide/vue';
import { ref } from 'vue';
import AdmissionSeatController from '@/actions/Konventix/Resources/Http/Controllers/AdmissionSeatController';
import { Button } from '@/components/ui/button';
import {
    assignedByOrganiserMessage,
    eventClosedMessage,
    noFreePlacesMessage,
} from './plan/labels';

/**
 * Resources' contribution to Admission's ticket page (#292 §6.4),
 * registered by `ResourcesServiceProvider::registerSlots()` on
 * `admission.ticket.show`: the way into the per-ticket picker, and the way
 * out of a seat already chosen. `seat` is null when the ticket has no seat
 * claim or the viewer may not act on it, and then this renders nothing.
 *
 * An `assign` claim is the organiser's to place: the same message the
 * registration page shows, no button. `noFreePlaces` reuses the picker's
 * own wording so the two never disagree about "category full" (#282,
 * 2026-09-24: `noFreePlacesMessage()` now takes `categoryNames`, but
 * `TicketSeatActionData` carries none — out of this task's scope — so this
 * surface renders the nameless variant of the sentence).
 *
 * A crew ticket's seat (`pickUrl` set, #803 follow-up) leads into the crew-seat
 * registration's picker, names the place itself (the holder band reads
 * Admission's read model, which has no booking for it) and has no "Give up".
 *
 * A closed event (`seat.eventClosed`, D-RES-15, ADR-0092) takes the buttons away:
 * nobody chooses, changes or gives up a seat any more, and the slot says why.
 */
type Seat = Konventix.Resources.Data.TicketSeatActionData;

const props = defineProps<{ seat: Seat | null }>();

const busy = ref(false);

function giveUp(): void {
    if (busy.value || !props.seat) {
        return;
    }

    busy.value = true;
    router.delete(
        AdmissionSeatController.destroy.url({
            admission: props.seat.admissionId,
        }),
        {
            preserveScroll: true,
            onFinish: () => {
                busy.value = false;
            },
        },
    );
}
</script>

<template>
    <div v-if="props.seat" class="flex flex-wrap items-center gap-2">
        <p
            v-if="props.seat.eventClosed"
            role="status"
            class="text-sm text-text-muted"
            data-test="event-closed"
        >
            {{ eventClosedMessage() }}
        </p>
        <p
            v-else-if="props.seat.seatingMode === 'assign'"
            role="status"
            class="text-sm text-text-muted"
        >
            {{ assignedByOrganiserMessage() }}
        </p>
        <template v-else>
            <Link
                :href="
                    props.seat.pickUrl ??
                    AdmissionSeatController.show.url({
                        admission: props.seat.admissionId,
                    })
                "
                class="inline-flex min-h-11 items-center gap-2 rounded-controls edge-controls border-border px-4 py-2 text-sm font-medium text-text shadow-controls-flat hover:border-accent"
            >
                <Armchair class="size-4" aria-hidden="true" />
                {{
                    props.seat.placeLabel
                        ? $t('Change seat')
                        : $t('Choose a seat')
                }}
            </Link>
            <p
                v-if="props.seat.pickUrl && props.seat.placeLabel"
                class="text-sm text-text-muted"
                data-test="crew-seat-place"
            >
                {{ $t('Your seat') }}: {{ props.seat.placeLabel }}
            </p>
            <Button
                v-if="props.seat.placeLabel && !props.seat.pickUrl"
                type="button"
                variant="ghost"
                :disabled="busy"
                @click="giveUp"
            >
                <X class="size-4" aria-hidden="true" />
                {{ $t('Give up seat') }}
            </Button>
            <p
                v-else-if="props.seat.noFreePlaces"
                role="status"
                class="text-sm text-text-muted"
            >
                {{ noFreePlacesMessage([]) }}
            </p>
        </template>
    </div>
</template>
