<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { CalendarDays, MapPin } from '@lucide/vue';
import { formatEventDateTime, formatEventRange } from '@/lib/datetime';
import { show as showEvent } from '@/routes/event';

/**
 * The brand's public event list — the "Events" entry in the topbar.
 *
 * Times are the organizer's promised wall clock (ADR-0027) sent as ISO 8601
 * instants in the event's own zone and worded here on that clock, in the
 * reader's language (ADR-0088). The upcoming/past split is the server's —
 * only it compares real instants across events in different zones.
 */
const props = defineProps<{
    upcoming: Konventix.Event.Data.PublicEventSummaryData[];
    past: Konventix.Event.Data.PublicEventSummaryData[];
}>();
</script>

<template>
    <Head :title="$t('Events')" />

    <div
        class="mx-auto flex w-full max-w-3xl flex-col gap-10 p-6 text-text lg:p-8"
    >
        <h1 class="text-3xl font-semibold">{{ $t('Events') }}</h1>

        <p
            v-if="props.upcoming.length === 0 && props.past.length === 0"
            class="text-sm text-text-muted"
        >
            {{ $t('Nothing announced yet.') }}
        </p>

        <section
            v-if="props.upcoming.length > 0"
            class="flex flex-col gap-4"
            aria-labelledby="upcoming-events"
        >
            <h2 id="upcoming-events" class="text-lg font-medium">
                {{ $t('Upcoming') }}
            </h2>

            <ul class="flex flex-col gap-4">
                <li v-for="event in props.upcoming" :key="event.slug">
                    <Link
                        :href="showEvent(event.slug).url"
                        class="flex flex-col gap-2 rounded-surfaces edge-surfaces border-border bg-surface-raised p-5 shadow-surfaces-flat transition hover:border-accent"
                    >
                        <div class="flex flex-wrap items-center gap-2">
                            <h3 class="text-xl font-semibold">
                                {{ event.name }}
                            </h3>
                            <span
                                v-if="event.state === 'cancelled'"
                                class="rounded-controls-pill edge-controls-flat bg-danger/15 px-2 py-0.5 text-xs font-medium text-danger shadow-controls-flat"
                            >
                                {{ $t('Called off') }}
                            </span>
                            <span
                                v-else-if="event.state === 'running'"
                                class="rounded-controls-pill edge-controls-flat bg-success/15 px-2 py-0.5 text-xs font-medium text-success shadow-controls-flat"
                            >
                                {{ $t('Happening now') }}
                            </span>
                        </div>

                        <p
                            class="flex flex-wrap items-center gap-x-4 gap-y-1 text-sm text-text-muted"
                        >
                            <span class="flex items-center gap-2">
                                <CalendarDays
                                    class="size-4 shrink-0"
                                    aria-hidden="true"
                                />
                                {{
                                    formatEventRange(
                                        event.startsAt,
                                        event.endsAt,
                                        event.timezone,
                                    )
                                }}
                            </span>
                            <span
                                v-if="event.venue"
                                class="flex items-center gap-2"
                            >
                                <MapPin class="size-4 shrink-0" />
                                {{ event.venue }}
                            </span>
                        </p>

                        <p
                            v-if="event.description"
                            class="max-w-prose text-sm text-text-muted"
                        >
                            {{ event.description }}
                        </p>
                    </Link>
                </li>
            </ul>
        </section>

        <section
            v-if="props.past.length > 0"
            class="flex flex-col gap-3"
            aria-labelledby="past-events"
        >
            <h2 id="past-events" class="text-lg font-medium">
                {{ $t('Past') }}
            </h2>

            <ul class="flex flex-col">
                <li
                    v-for="event in props.past"
                    :key="event.slug"
                    class="border-b border-border last:border-b-0"
                >
                    <Link
                        :href="showEvent(event.slug).url"
                        class="flex flex-wrap items-baseline gap-x-3 gap-y-1 py-3 hover:text-accent"
                    >
                        <span class="font-medium">{{ event.name }}</span>
                        <span class="text-sm text-text-muted">
                            {{
                                formatEventDateTime(
                                    event.startsAt,
                                    event.timezone,
                                    { timeStyle: undefined },
                                )
                            }}
                        </span>
                    </Link>
                </li>
            </ul>
        </section>
    </div>
</template>
