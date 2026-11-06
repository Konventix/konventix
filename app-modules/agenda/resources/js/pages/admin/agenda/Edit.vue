<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import AdminPageHeader from '@/components/admin/AdminPageHeader.vue';
import { show as showEvent } from '@/routes/admin/events';
import AgendaItemsCard from '../../../components/admin/AgendaItemsCard.vue';
import AgendaTracksLocationsForm from '../../../components/admin/AgendaTracksLocationsForm.vue';
import CompetitionSelection from '../../../components/admin/CompetitionSelection.vue';

/**
 * The programme editor (design §6): tracks, places and items for one
 * event, under `ManageAgenda`.
 *
 * **Two different kinds of write, so two different forms.** Tracks and
 * places are saved as whole sets — `SaveTracks`/`SaveLocations` take the
 * complete desired state and derive creates, renames and deletions from it,
 * which is what lets renaming a track rename it on every item at once. An
 * item is saved one at a time, because publishing one and calling one off
 * are separate acts with separate announcements behind them (design §7),
 * and a `state` field on a form would emit none of them.
 *
 * **Order is buttons, not dragging.** No drag library is installed and none
 * may be added; up/down renumber `position`, which is the only thing the
 * grid reads.
 *
 * **The two times may each be left empty.** D-AGD-04 allows three shapes —
 * both ends, a start only ("Einlass ab 12:00"), an end only ("bis 08:00") —
 * and only "neither" is refused, by the check constraint and by
 * `AgendaItemData`'s rules. `DateTimeField` speaks the operator's own wall
 * clock and `toInstant()` resolves it against their zone before it is
 * posted (`.ai/rules/js.md`); the *event's* zone is where those instants
 * are read back out on the public page, which is why the operator's clock
 * here and the participant's clock there are not the same number.
 */
type ItemRow = Konventix.Agenda.Data.AgendaEditorItemData;

const props = defineProps<{
    event: {
        id: string;
        name: string | null;
        slug: string | null;
        timezone: string;
    };
    tracks: Konventix.Agenda.Data.TrackData[];
    locations: Konventix.Agenda.Data.LocationData[];
    items: ItemRow[];
    days: { day_id: string; date: string; label: string | null }[];
    competitions: Konventix.Agenda.Data.CompetitionSelectionRowData[];
}>();
</script>

<template>
    <Head
        :title="$t('Programme — :event', { event: props.event.name ?? '' })"
    />

    <div class="flex max-w-4xl flex-col gap-6">
        <AdminPageHeader
            :title="$t('Programme')"
            :description="
                $t(
                    'Tracks, locations and items — item times are stored as instants and shown in the event’s zone (:timezone) on the public page',
                    { timezone: props.event.timezone },
                )
            "
        >
            <Link
                :href="showEvent(props.event.id).url"
                class="text-sm text-text-muted hover:text-text"
            >
                {{ $t('Dashboard') }}
            </Link>
        </AdminPageHeader>

        <!-- The event's days, as Agenda was told them (ADR-0004). An item
             outside all of them is still saved and still published — it
             simply has no day to appear under, which is worth seeing here
             rather than discovering on the public page. -->
        <p v-if="props.days.length > 0" class="text-sm text-text-muted">
            {{ $t('Event days:') }}
            <span v-for="(day, index) in props.days" :key="day.day_id">
                <span v-if="index > 0">, </span>{{ day.date
                }}<span v-if="day.label"> ({{ day.label }})</span>
            </span>
        </p>
        <p v-else class="text-sm text-warning" role="status">
            {{
                $t(
                    'This event has no days yet — the public programme has nothing to group items under until it does.',
                )
            }}
        </p>

        <AgendaTracksLocationsForm
            :event-id="props.event.id"
            :tracks="props.tracks"
            :locations="props.locations"
        />

        <!-- The competition half (design §4.5, D-AGD-02): its own form. -->
        <CompetitionSelection
            :event-id="props.event.id"
            :competitions="props.competitions"
            :tracks="props.tracks"
        />

        <AgendaItemsCard
            :event-id="props.event.id"
            :items="props.items"
            :tracks="props.tracks"
            :locations="props.locations"
        />
    </div>
</template>
