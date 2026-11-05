<script setup lang="ts">
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { Plus, Star, Trash2 } from '@lucide/vue';
import { trans } from 'laravel-vue-i18n';
import { computed, ref } from 'vue';
import AdminPageHeader from '@/components/admin/AdminPageHeader.vue';
import MediaPicker from '@/components/admin/MediaPicker.vue';
import DateField from '@/components/datetime/DateField.vue';
import TimeField from '@/components/datetime/TimeField.vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { NativeSelect } from '@/components/ui/native-select';
import { useAdminCapabilities } from '@/composables/useAdminCapabilities';
import { useUnsavedChanges } from '@/composables/useUnsavedChanges';
import {
    show as showEvent,
    update as updateEvent,
} from '@/routes/admin/events';
import {
    destroy as unassignVenue,
    store as assignVenue,
} from '@/routes/admin/events/venues';
import { nextEventDay } from '../../../lib/eventDays';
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
type Props = {
    event: {
        id: string;
        state: string;
        name: string;
        slug: string;
        /** #309: the old system's slug, answered with a 301 onto `slug`. */
        legacySlug: string | null;
        description: string | null;
        startsAt: string;
        endsAt: string;
        timezone: string;
        visibility: string;
        reentryPolicy: string;
        /** ADR-0064: the per-event attendee-list switch. */
        attendeeListVisibility: string;
        /** ADR-0089: names on the public seat plan, for people who opted in. */
        seatNamesPublic: boolean;
        predecessorEventId: string | null;
        bannerMediaId: string | null;
        ticketImageMediaId: string | null;
        brandId: string;
    };
    /**
     * `day_ends_at` is the wire key, posted verbatim: `HH:MM` when the day
     * ends after midnight (D-HUB-01), null for 00:00 of the next day.
     */
    days: { date: string; label: string | null; day_ends_at: string | null }[];
    venues: { id: string; name: string; city: string; isPrimary: boolean }[];
    availableVenues: { id: string; name: string; city: string }[];
    /** The brand's images for the banner picker (#292). */
    media: Konventix.Platform.Data.MediaItemData[];
};

const props = defineProps<Props>();
const { canManageMedia } = useAdminCapabilities();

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
    predecessorEventId: props.event.predecessorEventId,
    bannerMediaId: props.event.bannerMediaId,
    ticketImageMediaId: props.event.ticketImageMediaId,
    days: [...props.days],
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

/**
 * In the script, not the template: the sample path's angle brackets would
 * read as a tag to the template parser.
 */
function legacySlugHint(): string {
    return trans(
        "Optional. The slug a previous system published this event under: /events/<legacy slug> redirects permanently to this event's page. It must not match any event's slug or another event's legacy slug.",
    );
}

function submit(): void {
    form.put(updateEvent(props.event.id).url, { preserveScroll: true });
}

/**
 * #668: the new row starts on the likely day, so a multi-day event is entered
 * by pressing the button, not by typing every date. The operator's own dates
 * are never rewritten; this only builds the row that is added.
 */
function addDay(): void {
    form.days.push(nextEventDay(form.days, form.startsAt, form.endsAt));
}

function removeDay(index: number): void {
    form.days.splice(index, 1);
}

const venueToAssign = ref(props.availableVenues[0]?.id ?? '');
const assignAsPrimary = ref(false);

function submitVenue(): void {
    router.post(
        assignVenue(props.event.id).url,
        { venue_id: venueToAssign.value, is_primary: assignAsPrimary.value },
        { preserveScroll: true },
    );
}

function removeVenue(venueId: string): void {
    router.delete(unassignVenue([props.event.id, venueId]).url, {
        preserveScroll: true,
    });
}

function promoteVenue(venueId: string): void {
    router.post(
        assignVenue(props.event.id).url,
        { venue_id: venueId, is_primary: true },
        { preserveScroll: true },
    );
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
                    <div class="grid grid-cols-2 gap-4">
                        <div class="grid gap-2">
                            <Label for="edit-name">{{ $t('Name') }}</Label>
                            <Input id="edit-name" v-model="form.name" />
                            <InputError :message="form.errors.name" />
                        </div>
                        <div class="grid gap-2">
                            <Label for="edit-slug">{{ $t('Slug') }}</Label>
                            <Input id="edit-slug" v-model="form.slug" />
                            <InputError :message="form.errors.slug" />
                        </div>
                    </div>
                    <div class="grid gap-2">
                        <Label for="edit-legacy-slug">
                            {{ $t('Legacy slug (redirect)') }}
                        </Label>
                        <Input
                            id="edit-legacy-slug"
                            v-model="form.legacySlug"
                            aria-describedby="edit-legacy-slug-hint"
                        />
                        <p
                            id="edit-legacy-slug-hint"
                            class="text-xs text-text-muted"
                        >
                            {{ legacySlugHint() }}
                        </p>
                        <InputError :message="form.errors.legacySlug" />
                    </div>
                    <div class="grid gap-2">
                        <Label for="edit-description">{{
                            $t('Description')
                        }}</Label>
                        <Input
                            id="edit-description"
                            v-model="form.description"
                        />
                        <InputError :message="form.errors.description" />
                    </div>
                    <div class="grid gap-2">
                        <!-- The banner (#292): on the ticket page, the ticket
                             PDF, the public event page and every mail. -->
                        <MediaPicker
                            v-model="form.bannerMediaId"
                            :label="$t('Banner')"
                            :media="props.media"
                            :brand-id="props.event.brandId"
                            :can-upload="canManageMedia"
                        />
                        <p class="text-xs text-text-muted">
                            {{
                                $t(
                                    'A wide picture — it heads the ticket, the public event page and every mail about this event.',
                                )
                            }}
                        </p>
                        <InputError :message="form.errors.bannerMediaId" />
                    </div>
                    <div class="grid gap-2">
                        <MediaPicker
                            v-model="form.ticketImageMediaId"
                            :label="$t('Ticket image')"
                            :media="props.media"
                            :brand-id="props.event.brandId"
                            :can-upload="canManageMedia"
                        />
                        <p class="text-xs text-text-muted">
                            {{
                                $t(
                                    'Shown on tickets and in the ticket PDF instead of the banner. Leave empty to use the banner.',
                                )
                            }}
                        </p>
                        <InputError :message="form.errors.ticketImageMediaId" />
                    </div>
                    <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                        <DateField
                            id="edit-starts-date"
                            v-model="startsOn"
                            :label="$t('Starts on')"
                            :error="form.errors.startsAt"
                        />
                        <TimeField
                            id="edit-starts-time"
                            v-model="startsAtTime"
                            :label="$t('Starts at')"
                            :hint="$t('The event\'s own clock, not yours.')"
                        />
                        <DateField
                            id="edit-ends-date"
                            v-model="endsOn"
                            :label="$t('Ends on')"
                            :error="form.errors.endsAt"
                        />
                        <TimeField
                            id="edit-ends-time"
                            v-model="endsAtTime"
                            :label="$t('Ends at')"
                            :hint="$t('The event\'s own clock, not yours.')"
                        />
                        <div class="grid gap-2 sm:col-span-2">
                            <Label for="edit-tz">{{ $t('Timezone') }}</Label>
                            <Input
                                id="edit-tz"
                                v-model="form.timezone"
                                aria-describedby="edit-tz-hint edit-tz-error"
                            />
                            <p
                                id="edit-tz-hint"
                                class="text-xs text-text-muted"
                            >
                                {{
                                    $t(
                                        'The zone the two clocks above are read in — an IANA name such as Europe/Berlin.',
                                    )
                                }}
                            </p>
                            <InputError
                                id="edit-tz-error"
                                :message="form.errors.timezone"
                            />
                        </div>
                    </div>
                    <div class="grid grid-cols-2 gap-4">
                        <div class="grid gap-2">
                            <Label for="edit-visibility">{{
                                $t('Visibility')
                            }}</Label>
                            <NativeSelect
                                id="edit-visibility"
                                v-model="form.visibility"
                            >
                                <option value="public">
                                    {{ $t('Public') }}
                                </option>
                                <option value="unlisted">
                                    {{ $t('Unlisted') }}
                                </option>
                            </NativeSelect>
                        </div>
                        <div class="grid gap-2">
                            <Label for="edit-reentry">{{
                                $t('Re-entry policy')
                            }}</Label>
                            <NativeSelect
                                id="edit-reentry"
                                v-model="form.reentryPolicy"
                            >
                                <option value="unlimited">
                                    {{ $t('Unlimited') }}
                                </option>
                                <option value="once_per_day">
                                    {{ $t('Once per day') }}
                                </option>
                                <option value="once_only">
                                    {{ $t('Once only') }}
                                </option>
                            </NativeSelect>
                        </div>
                    </div>
                    <div class="grid gap-2">
                        <Label for="edit-attendee-list">{{
                            $t('Attendee list')
                        }}</Label>
                        <NativeSelect
                            id="edit-attendee-list"
                            v-model="form.attendeeListVisibility"
                            aria-describedby="edit-attendee-list-hint"
                        >
                            <option value="off">{{ $t('Off') }}</option>
                            <option value="members">
                                {{
                                    $t(
                                        'Count for everyone, names for signed-in members',
                                    )
                                }}
                            </option>
                            <option value="public">
                                {{ $t('Names for everyone') }}
                            </option>
                        </NativeSelect>
                        <p
                            id="edit-attendee-list-hint"
                            class="text-sm text-text-muted"
                        >
                            {{
                                $t(
                                    'Only confirmed registrants who opted in on their profile are ever named, by username.',
                                )
                            }}
                        </p>
                        <InputError
                            :message="form.errors.attendeeListVisibility"
                        />
                    </div>
                    <div class="grid gap-2">
                        <label
                            class="flex items-start gap-2 text-sm"
                            for="edit-seat-names"
                        >
                            <input
                                id="edit-seat-names"
                                v-model="form.seatNamesPublic"
                                type="checkbox"
                                class="mt-1 size-4 accent-accent"
                                aria-describedby="edit-seat-names-hint"
                            />
                            <span>
                                <span class="block">{{
                                    $t('Names on the public seating plan')
                                }}</span>
                                <span
                                    id="edit-seat-names-hint"
                                    class="block text-text-muted"
                                    >{{
                                        $t(
                                            'Only people who opted in on their profile are ever named, by username, on the place that is theirs.',
                                        )
                                    }}</span
                                >
                            </span>
                        </label>
                        <InputError :message="form.errors.seatNamesPublic" />
                    </div>
                </CardContent>
            </Card>

            <Card class="border-border bg-surface">
                <CardHeader
                    ><CardTitle>{{ $t('Days') }}</CardTitle></CardHeader
                >
                <CardContent class="flex flex-col gap-3">
                    <div
                        v-for="(day, index) in form.days"
                        :key="index"
                        class="flex items-end gap-2"
                    >
                        <DateField
                            :id="`edit-day-${index}-date`"
                            v-model="day.date"
                            :label="$t('Date')"
                            class="w-44"
                        />
                        <div class="grid flex-1 gap-2">
                            <Label :for="`edit-day-${index}-label`">
                                {{ $t('Label (optional)') }}
                            </Label>
                            <Input
                                :id="`edit-day-${index}-label`"
                                :model-value="day.label ?? ''"
                                @update:model-value="
                                    day.label = String($event) || null
                                "
                            />
                        </div>
                        <TimeField
                            :id="`edit-day-${index}-ends`"
                            :model-value="day.day_ends_at ?? ''"
                            :label="$t('Day ends at')"
                            class="w-32"
                            :error="form.errors[`days.${index}.day_ends_at`]"
                            @update:model-value="
                                day.day_ends_at = String($event) || null
                            "
                        />
                        <Button
                            type="button"
                            variant="ghost"
                            size="sm"
                            @click="removeDay(index)"
                        >
                            <Trash2 class="size-4 text-danger" />
                        </Button>
                    </div>
                    <Button
                        type="button"
                        variant="secondary"
                        size="sm"
                        class="self-start"
                        @click="addDay"
                    >
                        <Plus class="size-4" />
                        {{ $t('Add day') }}
                    </Button>
                    <p class="text-xs text-text-muted">
                        {{
                            $t(
                                'Empty = 00:00. Times before 12:00 mean the night after this day (03:00 = 3 a.m. after the date).',
                            )
                        }}
                    </p>
                    <InputError :message="form.errors.days" />
                </CardContent>
            </Card>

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

        <Card class="border-border bg-surface">
            <CardHeader
                ><CardTitle>{{ $t('Venues') }}</CardTitle></CardHeader
            >
            <CardContent class="flex flex-col gap-4">
                <p
                    v-if="props.venues.length === 0"
                    class="text-sm text-text-muted"
                >
                    {{ $t('No venue assigned — online-only event.') }}
                </p>
                <div
                    v-for="venue in props.venues"
                    :key="venue.id"
                    class="flex items-center gap-3"
                >
                    <span class="font-medium">{{ venue.name }}</span>
                    <span class="text-sm text-text-muted">{{
                        venue.city
                    }}</span>
                    <span
                        v-if="venue.isPrimary"
                        class="rounded-full bg-accent/15 px-2 py-0.5 text-xs text-accent"
                    >
                        {{ $t('primary') }}
                    </span>
                    <Button
                        v-else
                        type="button"
                        variant="ghost"
                        size="sm"
                        :title="$t('Make primary')"
                        @click="promoteVenue(venue.id)"
                    >
                        <Star class="size-4" />
                    </Button>
                    <Button
                        type="button"
                        variant="ghost"
                        size="sm"
                        @click="removeVenue(venue.id)"
                    >
                        <Trash2 class="size-4 text-danger" />
                    </Button>
                </div>

                <form
                    v-if="props.availableVenues.length > 0"
                    class="flex items-end gap-2"
                    @submit.prevent="submitVenue"
                >
                    <div class="grid flex-1 gap-1">
                        <Label for="assign-venue" class="text-xs">{{
                            $t('Assign venue')
                        }}</Label>
                        <NativeSelect id="assign-venue" v-model="venueToAssign">
                            <option
                                v-for="venue in props.availableVenues"
                                :key="venue.id"
                                :value="venue.id"
                            >
                                {{ venue.name }} — {{ venue.city }}
                            </option>
                        </NativeSelect>
                    </div>
                    <label
                        class="flex items-center gap-1 pb-2 text-sm text-text-muted"
                    >
                        <input v-model="assignAsPrimary" type="checkbox" />
                        {{ $t('primary') }}
                    </label>
                    <Button type="submit" variant="secondary">{{
                        $t('Assign')
                    }}</Button>
                </form>
            </CardContent>
        </Card>
    </div>
</template>
