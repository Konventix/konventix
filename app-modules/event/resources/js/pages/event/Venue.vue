<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import { MapPin } from '@lucide/vue';
import { trans } from 'laravel-vue-i18n';
import { computed } from 'vue';
import { formatTime } from '@/lib/datetime';
import MapLinks from '../../components/MapLinks.vue';
import VenueCarousel from '../../components/VenueCarousel.vue';
import { weekdays } from '../../lib/venueForm';

/**
 * The public venue page. Every section is optional and renders only when
 * the operator filled it in — a venue with nothing but an address is an
 * address, not a page of empty headings.
 *
 * "Open in maps" is a set of plain links built by the controller and chosen
 * from by `MapLinks` (D-EVT-18), not an embedded map: no third-party frame on
 * a public page, and nothing to consent to.
 */
type MapLinksData = Konventix.Event.Data.MapLinksData;

type Place = {
    label: string;
    address: string | null;
    mapLinks: MapLinksData | null;
};

type Props = {
    venue: {
        name: string;
        description: string | null;
        addressLine1: string;
        addressLine2: string | null;
        postalCode: string;
        city: string;
        countryCode: string;
        accessNotes: string | null;
        publicTransport: string | null;
        seatPlanReference: string | null;
        mapLinks: MapLinksData | null;
    };
    images: { url: string; alt: string | null }[];
    openingTimes: { dayOfWeek: number; opensAt: string; closesAt: string }[];
    parkingSpots: Place[];
    loadingZones: Place[];
};

const props = defineProps<Props>();

const days = weekdays();

function weekday(dayOfWeek: number): string {
    return (
        days.find((day) => day.value === dayOfWeek)?.label ??
        trans('Day :number', { number: String(dayOfWeek) })
    );
}

/** The two place lists, and only the ones that have anything in them. */
const placeLists = computed(() =>
    [
        { key: 'parking', title: trans('Parking'), places: props.parkingSpots },
        {
            key: 'loading',
            title: trans('Loading zones'),
            places: props.loadingZones,
        },
    ].filter((list) => list.places.length > 0),
);
</script>

<template>
    <Head :title="props.venue.name" />

    <div
        class="mx-auto flex w-full max-w-3xl flex-col gap-10 p-6 text-text lg:p-8"
    >
        <VenueCarousel
            v-if="props.images.length > 0"
            :images="props.images"
            :label="props.venue.name"
        />

        <header class="flex flex-col gap-3">
            <h1 class="text-4xl font-semibold">{{ props.venue.name }}</h1>
            <p class="flex items-start gap-2 text-text-muted">
                <MapPin class="mt-1 size-4 shrink-0" />
                <span>
                    {{ props.venue.addressLine1 }}
                    <template v-if="props.venue.addressLine2">
                        , {{ props.venue.addressLine2 }}
                    </template>
                    <br />
                    {{ props.venue.postalCode }} {{ props.venue.city }},
                    {{ props.venue.countryCode }}
                </span>
            </p>
            <MapLinks
                v-if="props.venue.mapLinks"
                :links="props.venue.mapLinks"
            />
        </header>

        <section
            v-if="props.venue.description"
            class="flex flex-col gap-2"
            aria-labelledby="venue-about"
        >
            <h2 id="venue-about" class="text-lg font-medium">
                {{ $t('About') }}
            </h2>
            <p class="max-w-prose whitespace-pre-line text-text-muted">
                {{ props.venue.description }}
            </p>
        </section>

        <section
            v-if="props.venue.publicTransport || props.venue.accessNotes"
            class="flex flex-col gap-3"
            aria-labelledby="venue-getting-there"
        >
            <h2 id="venue-getting-there" class="text-lg font-medium">
                {{ $t('Getting there') }}
            </h2>
            <p
                v-if="props.venue.publicTransport"
                class="max-w-prose whitespace-pre-line text-text-muted"
            >
                {{ props.venue.publicTransport }}
            </p>
            <p
                v-if="props.venue.accessNotes"
                class="max-w-prose whitespace-pre-line text-text-muted"
            >
                {{ props.venue.accessNotes }}
            </p>
        </section>

        <section
            v-for="list in placeLists"
            :key="list.key"
            class="flex flex-col gap-2"
            :aria-labelledby="`venue-${list.key}`"
        >
            <h2 :id="`venue-${list.key}`" class="text-lg font-medium">
                {{ list.title }}
            </h2>
            <ul class="flex flex-col gap-3">
                <li
                    v-for="place in list.places"
                    :key="place.label"
                    class="flex flex-col gap-0.5"
                >
                    <span class="font-medium">{{ place.label }}</span>
                    <span v-if="place.address" class="text-sm text-text-muted">
                        {{ place.address }}
                    </span>
                    <MapLinks
                        v-if="place.mapLinks"
                        :links="place.mapLinks"
                        :place-name="place.label"
                    />
                </li>
            </ul>
        </section>

        <section
            v-if="props.openingTimes.length > 0"
            class="flex flex-col gap-2"
            aria-labelledby="venue-opening-times"
        >
            <h2 id="venue-opening-times" class="text-lg font-medium">
                {{ $t('Opening times') }}
            </h2>
            <ul class="flex flex-col gap-1 text-text-muted">
                <li
                    v-for="period in props.openingTimes"
                    :key="`${period.dayOfWeek}-${period.opensAt}`"
                    class="flex gap-3"
                >
                    <span class="w-28 shrink-0 text-text">
                        {{ weekday(period.dayOfWeek) }}
                    </span>
                    <span class="tabular-nums">
                        {{ formatTime(period.opensAt) }} –
                        {{ formatTime(period.closesAt) }}
                    </span>
                </li>
            </ul>
        </section>

        <section
            v-if="props.venue.seatPlanReference"
            class="flex flex-col gap-2"
            aria-labelledby="venue-seat-plan"
        >
            <h2 id="venue-seat-plan" class="text-lg font-medium">
                {{ $t('Seat plan') }}
            </h2>
            <p class="max-w-prose text-text-muted">
                {{ props.venue.seatPlanReference }}
            </p>
        </section>
    </div>
</template>
