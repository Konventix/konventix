<script setup lang="ts">
import { trans } from 'laravel-vue-i18n';
import { computed, ref, useId } from 'vue';
import { Button } from '@/components/ui/button';
import { Skeleton } from '@/components/ui/skeleton';
import EventPlanEmbed from './plan/EventPlanEmbed.vue';
import { useSeatLocation } from './plan/useSeatLocation';
import type { SeatSubjectKind } from './plan/useSeatLocation';

/**
 * Where they sit (F3c, D-RES-04): Resources' contribution to the admission
 * check-in desk and the competition check-in desk, registered for the slots
 * `admission.entrance.check-in` and `competition.desk.check-in`
 * (`ResourcesServiceProvider::registerSlots()`). The host page binds what it
 * has selected — `subjectIds` are ticket ids (`kind: 'admission'`) or user ids
 * (`kind: 'user'`) and `subjectNames` what it calls them; the slot's own props
 * are `eventId`, `kind`, `surface` (the desk's key for its last view) and
 * `available`. The host never reads Resources: this panel fetches the places
 * from `admin/events/{event}/seating/seats` and, when there are any, the plan
 * from `…/plan-data` (`EventPlanEmbed`).
 *
 * It says the answer in words first — each guest or player, their place with
 * its zone and category, or "no seat" — then draws the plan with the places
 * ringed, in the same turnable, viewpoint-aware view as the organiser's plan
 * page (the desk's own last view, remembered per device). The plan folds away
 * (`aria-expanded`); the words stay. A ticket that has no place of its own but
 * whose registration holds some says so instead of claiming them.
 *
 * A row ticket's holder (ADR-0090, #615) is told the way the ticket tells it:
 * "Reihe 3, Platz A-4" for a seat they picked, "Reihe 3 – Platz noch nicht
 * gewählt" while they have not — never the row's other places as if they were
 * theirs. The plan rings the picked seat, or every place of the row when none
 * is picked yet.
 *
 * Without `view-resources` — `available` false, or a 403 — it renders nothing
 * and shows no error: a desk account that may check people in need not see the
 * hall. Nothing is shown before something is selected.
 */
const props = defineProps<{
    eventId: string;
    kind: SeatSubjectKind;
    surface: string;
    available: boolean;
    subjectIds?: string[];
    subjectNames?: Record<string, string>;
    heading?: string;
}>();

const ids = computed(() => props.subjectIds ?? []);

const { entries, status } = useSeatLocation({
    eventId: () => props.eventId,
    kind: () => props.kind,
    ids: () => ids.value,
    enabled: () => props.available,
});

const open = ref(true);
const headingId = useId();
const bodyId = useId();

const shown = computed(
    () =>
        props.available && ids.value.length > 0 && status.value !== 'forbidden',
);

/** The places the plan rings: the seat each guest has, or — a row ticket's holder who has not picked — the row. */
const highlightedPlaceIds = computed(() => [
    ...new Set(
        entries.value.flatMap((entry) =>
            entry.places.length > 0
                ? entry.places.map((place) => place.id)
                : (entry.row?.placeIds ?? []),
        ),
    ),
]);

function nameOf(id: string): string {
    return props.subjectNames?.[id] ?? '';
}

function placeText(
    place: Konventix.Resources.Data.LocatedPlaceData,
    row: Konventix.Resources.Data.LocatedRowData | null,
): string {
    return [
        row === null
            ? place.ref
            : trans(':row, place :place', { row: row.label, place: place.ref }),
        place.zone,
        place.category,
    ]
        .filter((part): part is string => !!part)
        .join(' · ');
}
</script>

<template>
    <section
        v-if="shown"
        class="flex flex-col gap-3 rounded-surfaces edge-surfaces border-border bg-surface-raised p-4 shadow-surfaces-flat"
        :aria-labelledby="headingId"
        data-test="seat-locator"
    >
        <div class="flex flex-wrap items-center gap-2">
            <h2 :id="headingId" class="text-base font-medium text-text">
                {{ heading ?? $t('Seat on the plan') }}
            </h2>
            <Button
                v-if="highlightedPlaceIds.length > 0"
                type="button"
                variant="ghost"
                size="sm"
                class="ml-auto"
                :aria-expanded="open"
                :aria-controls="bodyId"
                data-test="seat-locator-toggle"
                @click="open = !open"
            >
                {{ open ? $t('Hide the plan') : $t('Show the plan') }}
            </Button>
        </div>

        <div role="status" aria-live="polite" class="flex flex-col gap-1">
            <Skeleton
                v-if="status === 'idle' || status === 'loading'"
                class="h-5 w-64"
            />
            <p
                v-else-if="status === 'failed'"
                class="text-sm text-text-muted"
                data-test="seat-locator-failed"
            >
                {{ $t('The seat could not be looked up.') }}
            </p>
            <ul v-else class="flex flex-col gap-1 text-sm">
                <li
                    v-for="entry in entries"
                    :key="entry.subjectId"
                    data-test="seat-locator-entry"
                >
                    <span
                        v-if="nameOf(entry.subjectId) !== ''"
                        class="font-medium text-text"
                    >
                        {{ nameOf(entry.subjectId) }}:
                    </span>
                    <span
                        v-if="entry.places.length === 0 && entry.row"
                        class="text-text"
                        data-test="seat-locator-row"
                    >
                        {{
                            $t(':row – place not chosen yet', {
                                row: entry.row.label,
                            })
                        }}
                    </span>
                    <span
                        v-else-if="entry.places.length === 0"
                        class="text-text-muted"
                    >
                        {{ $t('No seat assigned') }}
                    </span>
                    <span v-else class="text-text">
                        {{
                            entry.places
                                .map((place) => placeText(place, entry.row))
                                .join('; ')
                        }}
                    </span>
                    <span
                        v-if="entry.fromRegistration"
                        class="block text-xs text-text-muted"
                    >
                        {{
                            $t(
                                'These places belong to the ticket’s registration and are not tied to this ticket.',
                            )
                        }}
                    </span>
                </li>
            </ul>
        </div>

        <div v-show="open" :id="bodyId">
            <EventPlanEmbed
                v-if="highlightedPlaceIds.length > 0"
                :event-id="eventId"
                :surface="surface"
                :highlighted-place-ids="highlightedPlaceIds"
                :poll="false"
                compact
            />
        </div>
    </section>
</template>
