<script setup lang="ts">
import { Head, Link, useForm } from '@inertiajs/vue3';
import { computed } from 'vue';
import AdminPageHeader from '@/components/admin/AdminPageHeader.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { useUnsavedChanges } from '@/composables/useUnsavedChanges';
import {
    show as showEvent,
    update as updateEvent,
} from '@/routes/admin/events';
import EventAccessFields from '../../../components/admin/EventAccessFields.vue';
import EventDaysCard from '../../../components/admin/EventDaysCard.vue';
import EventIdentityFields from '../../../components/admin/EventIdentityFields.vue';
import EventScheduleFields from '../../../components/admin/EventScheduleFields.vue';
import EventVenuesCard from '../../../components/admin/EventVenuesCard.vue';
import LanDetailsCard from '../../../components/admin/LanDetailsCard.vue';
import { joinWallClock, wallClockParts } from '../../../lib/wallClock';

/**
 * Event editing: details (EventData shape), the day set (D-ADM-04), and
 * venue assignment (D-EVT-15). Times are wall-clock strings + zone
 * (ADR-0027) — never a `datetime-local` control, whose value the browser
 * would resolve against the *reader's* zone and turn into an instant.
 *
 * `DateField` and `TimeField` (#242) are exactly the right shape for one:
 * neither converts anything, because a date and a time on their own have no
 * offset to convert against. They replace three free-text inputs that asked
 * the operator to type `Y-m-d H:i:s` by hand and had no labels on the day
 * rows at all.
 */
const props = defineProps<{
    event: {
        id: string;
        state: string;
        brandId: string;
    } & Konventix.Event.Data.EventData;
    /**
     * `day_ends_at` is the wire key, posted verbatim: `HH:MM` when the day
     * ends after midnight (D-HUB-01), null for 00:00 of the next day.
     */
    days: Konventix.Event.Data.EventDayFormData[];
    venues: Konventix.Event.Data.EventVenueLinkData[];
    availableVenues: Konventix.Event.Data.VenueOptionData[];
    /** The brand's images for the banner picker (#292). */
    media: Konventix.Platform.Data.MediaItemData[];
    lan: Konventix.Event.Data.LanDetailsCardData | null;
}>();
const form = useForm({
    name: props.event.name,
    slug: props.event.slug,
    legacySlug: props.event.legacySlug,
    description: props.event.description,
    startsAt: props.event.startsAt,
    endsAt: props.event.endsAt,
    timezone: props.event.timezone,
    visibility: props.event.visibility,
    reentryPolicy: props.event.reentryPolicy,
    attendeeListVisibility: props.event.attendeeListVisibility,
    seatNamesPublic: props.event.seatNamesPublic,
    seatNamesAttendees: props.event.seatNamesAttendees,
    predecessorEventId: props.event.predecessorEventId,
    bannerMediaId: props.event.bannerMediaId,
    ticketImageMediaId: props.event.ticketImageMediaId,
    days: props.days.map((day) => ({ ...day })),
});

const startsOn = computed({
    get: () => wallClockParts(form.startsAt)[0],
    set: (date: string) =>
        (form.startsAt = joinWallClock(
            form.startsAt,
            date,
            wallClockParts(form.startsAt)[1],
        )),
});

const startsAtTime = computed({
    get: () => wallClockParts(form.startsAt)[1],
    set: (time: string) =>
        (form.startsAt = joinWallClock(
            form.startsAt,
            wallClockParts(form.startsAt)[0],
            time,
        )),
});

const endsOn = computed({
    get: () => wallClockParts(form.endsAt)[0],
    set: (date: string) =>
        (form.endsAt = joinWallClock(
            form.endsAt,
            date,
            wallClockParts(form.endsAt)[1],
        )),
});

const endsAtTime = computed({
    get: () => wallClockParts(form.endsAt)[1],
    set: (time: string) =>
        (form.endsAt = joinWallClock(
            form.endsAt,
            wallClockParts(form.endsAt)[0],
            time,
        )),
});

useUnsavedChanges(() => form.isDirty);

function submit(): void {
    form.put(updateEvent(props.event.id).url, { preserveScroll: true });
}
</script>

<template>
    <Head :title="$t('Edit — :name', { name: props.event.name })" />

    <div class="flex max-w-3xl flex-col gap-6">
        <AdminPageHeader
            :title="props.event.name"
            :description="
                $t(
                    'Details, days and venues — times are wall-clock in the event\'s zone',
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

        <form class="flex flex-col gap-6" @submit.prevent="submit">
            <Card class="border-border bg-surface">
                <CardHeader
                    ><CardTitle>{{ $t('Details') }}</CardTitle></CardHeader
                >
                <CardContent class="flex flex-col gap-4">
                    <EventIdentityFields
                        v-model:name="form.name"
                        v-model:slug="form.slug"
                        v-model:legacy-slug="form.legacySlug"
                        v-model:description="form.description"
                        v-model:banner-media-id="form.bannerMediaId"
                        v-model:ticket-image-media-id="form.ticketImageMediaId"
                        :errors="form.errors"
                        :media="props.media"
                        :brand-id="props.event.brandId"
                    />
                    <EventScheduleFields
                        v-model:starts-on="startsOn"
                        v-model:starts-at-time="startsAtTime"
                        v-model:ends-on="endsOn"
                        v-model:ends-at-time="endsAtTime"
                        v-model:timezone="form.timezone"
                        :errors="form.errors"
                    />
                    <EventAccessFields
                        v-model:visibility="form.visibility"
                        v-model:reentry-policy="form.reentryPolicy"
                        v-model:attendee-list-visibility="
                            form.attendeeListVisibility
                        "
                        v-model:seat-names-public="form.seatNamesPublic"
                        v-model:seat-names-attendees="form.seatNamesAttendees"
                        :errors="form.errors"
                    />
                </CardContent>
            </Card>

            <EventDaysCard
                v-model:days="form.days"
                :starts-at="form.startsAt"
                :ends-at="form.endsAt"
                :errors="form.errors"
            />

            <div class="flex items-center gap-3 self-start">
                <Button type="submit" :disabled="form.processing">
                    {{ $t('Save changes') }}
                </Button>
                <span
                    v-if="form.isDirty"
                    role="status"
                    class="text-sm text-warning"
                >
                    {{ $t('Unsaved changes') }}
                </span>
            </div>
        </form>

        <EventVenuesCard
            :event-id="props.event.id"
            :venues="props.venues"
            :available-venues="props.availableVenues"
        />

        <LanDetailsCard v-if="props.lan" :card="props.lan" />
    </div>
</template>
