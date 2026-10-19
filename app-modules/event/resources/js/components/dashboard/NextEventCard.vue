<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import DashboardCard from '@/components/dashboard/DashboardCard.vue';
import { formatDateTime } from '@/lib/datetime';

/**
 * Event's card in the console dashboard's next-event zone (#525): per
 * selected brand its next event — the running one, else the published one
 * ending soonest (Event's `EventTimeline`) — with its start and end in the
 * brand's zone, and either "Running" or the calendar days until it starts
 * ("Starts today" on the day itself). With several brands the brand is named.
 * Registered by `EventServiceProvider::registerDashboardCards()`; the
 * figures come from `GET /admin/dashboard/event/next`, live.
 */
type NextEvent = Konventix.Event.Data.NextEventCardData;
type NextEventEntry = Konventix.Event.Data.NextEventData;

withDefaults(
    defineProps<{
        endpoint: string;
        period: string;
        live?: boolean;
    }>(),
    { live: false },
);

function noEvent(data: NextEvent): boolean {
    return data.events.length === 0;
}

// The brand's wall clock, whatever zone the viewer sits in.
function formatWhen(event: NextEventEntry, instant: string): string {
    return formatDateTime(instant, {
        dateStyle: 'medium',
        timeStyle: 'short',
        timeZone: event.timezone,
    });
}
</script>

<template>
    <DashboardCard
        :title="$t('Next event')"
        :endpoint="endpoint"
        :period="period"
        :live="live"
        :is-empty="noEvent"
        :empty-text="$t('No upcoming event.')"
    >
        <template #default="{ data }">
            <div class="flex flex-col gap-4">
                <section
                    v-for="event in data.events"
                    :key="event.eventId"
                    class="flex flex-col gap-2"
                    data-test="next-event"
                >
                    <div class="flex items-baseline justify-between gap-2">
                        <h4 class="text-sm font-medium text-text">
                            <Link
                                :href="event.url"
                                class="underline-offset-4 hover:underline"
                                data-test="next-event-link"
                                >{{ event.eventName }}</Link
                            >
                        </h4>
                        <span
                            v-if="event.running"
                            class="text-xs text-text-muted"
                            data-test="next-event-running"
                        >
                            {{ $t('Running') }}
                        </span>
                    </div>
                    <p
                        v-if="data.events.length > 1"
                        class="text-xs text-text-muted"
                    >
                        {{ event.brandName }}
                    </p>
                    <dl
                        class="grid grid-cols-[auto_1fr] gap-x-3 gap-y-1 text-sm"
                    >
                        <dt class="text-text-muted">{{ $t('Starts') }}</dt>
                        <dd class="text-text" data-test="next-event-starts">
                            {{ formatWhen(event, event.startsAt) }}
                        </dd>
                        <dt class="text-text-muted">{{ $t('Ends') }}</dt>
                        <dd class="text-text" data-test="next-event-ends">
                            {{ formatWhen(event, event.endsAt) }}
                        </dd>
                    </dl>
                    <p
                        v-if="event.daysToStart !== null"
                        class="text-sm text-text-muted"
                        data-test="next-event-days"
                    >
                        <template v-if="event.daysToStart === 0">{{
                            $t('Starts today')
                        }}</template>
                        <template v-else>
                            <span
                                class="text-2xl font-semibold text-text tabular-nums"
                                >{{ event.daysToStart }}</span
                            >
                            {{ $t('Days to start') }}
                        </template>
                    </p>
                </section>
            </div>
        </template>
    </DashboardCard>
</template>
