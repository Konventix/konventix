<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { CalendarDays, MapPin } from '@lucide/vue';
import { computed } from 'vue';
import ResponsiveImage from '@/components/ResponsiveImage.vue';
import { formatCalendarDate, formatEventRange } from '@/lib/datetime';
import { resolveRegisteredComponent } from '@/lib/moduleComponents';
import { show as showVenue } from '@/routes/venue';

/**
 * Public event landing page. The event's times are the organizer's promised
 * wall clock (ADR-0027) sent as the instants they are in the event's zone, ISO
 * 8601 with its offset, next to the zone's name. `formatEventRange()` words
 * them on the event's own clock in the reader's language, and names the zone
 * only to a reader whose own clock differs (ADR-0088).
 *
 * What a visitor can *do* here is not this page's business. Modules
 * contribute it through the `event.landing` slot (ADR-0003 enforcement point
 * 3) and resolve by name through the registered-component convention, so
 * Event imports nothing from Registration. A contribution whose component is
 * not in this build renders nothing rather than erroring. The
 * `event.landing.after` slot is the same contract for what belongs below the
 * event details (days and venues).
 */
type SlotContribution = {
    module: string;
    component: string;
    props: Record<string, unknown>;
};
// `EventLandingData` spelled out member by member: a bare namespaced type in
// an intersection fails the SFC compiler's macro type resolver (see
// `seating/Pick.vue`).
type Props = {
    event: Konventix.Event.Data.PublicEventData;
    days: Konventix.Event.Data.PublicEventDayData[];
    venues: Konventix.Event.Data.PublicEventVenueData[];
    slots: SlotContribution[];
    /** Contributions that belong below the days and venues. */
    slotsAfter: SlotContribution[];
};

const props = defineProps<Props>();

const when = computed(() =>
    formatEventRange(
        props.event.startsAt,
        props.event.endsAt,
        props.event.timezone,
    ),
);
</script>

<template>
    <Head :title="props.event.name" />

    <div
        class="mx-auto flex w-full max-w-3xl flex-col gap-10 p-6 text-text lg:p-8"
    >
        <header class="flex flex-col gap-3">
            <!-- The hero (#292): the same picture the ticket and the mails
                 wear. A plain <img>, not a background, so it has alt text
                 and prints. -->
            <ResponsiveImage
                v-if="props.event.bannerUrl"
                :src="props.event.bannerUrl"
                :srcset="props.event.bannerSrcset"
                sizes="(min-width: 768px) 768px, 100vw"
                priority
                :alt="props.event.bannerAlt ?? props.event.name"
                class="aspect-[3/1] w-full rounded-surfaces object-cover"
            />
            <p
                v-if="props.event.state === 'cancelled'"
                class="self-start rounded-controls-pill edge-controls-flat bg-danger/15 px-3 py-1 text-sm font-medium text-danger shadow-controls-flat"
            >
                {{ $t('Called off') }}
            </p>
            <h1 class="text-4xl font-semibold">{{ props.event.name }}</h1>
            <p class="flex items-center gap-2 text-text-muted">
                <CalendarDays class="size-4" aria-hidden="true" />
                {{ when }}
            </p>
            <p
                v-if="props.event.description"
                class="max-w-prose text-text-muted"
            >
                {{ props.event.description }}
            </p>
        </header>

        <template v-for="slot in props.slots" :key="slot.component">
            <component
                :is="resolveRegisteredComponent(slot.component)"
                v-if="resolveRegisteredComponent(slot.component)"
                v-bind="slot.props"
            />
        </template>

        <section v-if="props.days.length > 0" class="flex flex-col gap-2">
            <h2 class="text-lg font-medium">{{ $t('Days') }}</h2>
            <ul class="flex flex-col gap-3">
                <li
                    v-for="day in props.days"
                    :key="day.date"
                    class="flex items-baseline gap-3 text-text-muted"
                >
                    <span class="w-16 shrink-0 font-medium text-text">{{
                        $t('Day :number', { number: String(day.sequence) })
                    }}</span>
                    <span class="min-w-36 shrink-0 tabular-nums">{{
                        formatCalendarDate(day.date, {
                            weekday: 'short',
                            day: 'numeric',
                            month: 'short',
                            year: 'numeric',
                        })
                    }}</span>
                    <template v-if="day.label">
                        <span aria-hidden="true">—</span>
                        <span class="truncate">{{ day.label }}</span>
                    </template>
                </li>
            </ul>
        </section>

        <section v-if="props.venues.length > 0" class="flex flex-col gap-2">
            <h2 class="text-lg font-medium">
                {{ $tChoice('{1} Venue|[2,*] Venues', props.venues.length) }}
            </h2>
            <ul class="flex flex-col gap-3">
                <li
                    v-for="venue in props.venues"
                    :key="venue.slug"
                    class="flex items-start gap-3"
                >
                    <img
                        v-if="venue.imageUrl"
                        :src="venue.imageUrl"
                        :alt="venue.imageAlt ?? venue.name"
                        class="size-16 shrink-0 rounded-surfaces-inset object-cover"
                    />
                    <MapPin v-else class="mt-1 size-4 text-text-muted" />
                    <div>
                        <p class="font-medium">
                            <Link
                                :href="showVenue(venue.slug).url"
                                class="hover:underline"
                            >
                                {{ venue.name }}
                            </Link>
                            <span
                                v-if="
                                    venue.isPrimary && props.venues.length > 1
                                "
                                class="ml-1 rounded-controls-pill edge-controls-flat bg-accent/15 px-2 py-0.5 text-xs text-accent shadow-controls-flat"
                            >
                                {{ $t('Main venue') }}
                            </span>
                        </p>
                        <p class="text-sm text-text-muted">
                            {{ venue.addressLine1 }}, {{ venue.postalCode }}
                            {{ venue.city }}
                        </p>
                    </div>
                </li>
            </ul>
        </section>

        <template v-for="slot in props.slotsAfter" :key="slot.component">
            <component
                :is="resolveRegisteredComponent(slot.component)"
                v-if="resolveRegisteredComponent(slot.component)"
                v-bind="slot.props"
            />
        </template>
    </div>
</template>
