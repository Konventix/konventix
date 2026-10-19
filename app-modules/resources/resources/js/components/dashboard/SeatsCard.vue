<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import SegmentBar from '@/components/charts/SegmentBar.vue';
import DashboardCard from '@/components/dashboard/DashboardCard.vue';

/**
 * Resources' card in the console dashboard's next-event zone (#524): per
 * selected brand its next event — the running one, else the published one
 * ending soonest (Event's `EventTimeline`) — with the places of its
 * published plans split into booked, held and free. Blocked places are left
 * out of the bar and named under it, as the event's own seating card does;
 * the seats still without a place are demand, not a share of the places, so
 * they stand beside the bar as a link to the unplaced page. Registered by
 * `ResourcesServiceProvider::registerDashboardCards()`; the figures come from
 * `GET /admin/dashboard/resources/seats`, live.
 */
type Seats = Konventix.Resources.Data.SeatsCardData;
type SeatsEvent = Konventix.Resources.Data.SeatsEventData;

withDefaults(
    defineProps<{
        endpoint: string;
        period: string;
        live?: boolean;
    }>(),
    { live: false },
);

function noSeating(data: Seats): boolean {
    return data.events.length === 0;
}

function segments(
    event: SeatsEvent,
    labels: { booked: string; held: string; free: string },
) {
    return [
        { label: labels.booked, value: event.booked, color: 'var(--chart-2)' },
        { label: labels.held, value: event.held, color: 'var(--chart-4)' },
        { label: labels.free, value: event.free, color: 'var(--chart-3)' },
    ];
}
</script>

<template>
    <DashboardCard
        :title="$t('Seats of the next event')"
        :endpoint="endpoint"
        :period="period"
        :live="live"
        :is-empty="noSeating"
        :empty-text="$t('No seat plan published for the next event.')"
    >
        <template #default="{ data }">
            <div class="flex flex-col gap-4">
                <section
                    v-for="event in data.events"
                    :key="event.eventId"
                    class="flex flex-col gap-2"
                    data-test="seats-event"
                >
                    <div class="flex items-baseline justify-between gap-2">
                        <h4 class="text-sm font-medium text-text">
                            {{ event.eventName }}
                        </h4>
                        <span
                            v-if="event.running"
                            class="text-xs text-text-muted"
                            data-test="seats-running"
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
                    <SegmentBar
                        :title="$t('Seats: :event', { event: event.eventName })"
                        :segments="
                            segments(event, {
                                booked: $t('Booked'),
                                held: $t('Held'),
                                free: $t('Free'),
                            })
                        "
                    />
                    <p
                        v-if="event.blocked"
                        class="text-xs text-text-muted"
                        data-test="seats-blocked"
                    >
                        {{
                            $t(':count seats blocked', {
                                count: String(event.blocked),
                            })
                        }}
                    </p>
                    <Link
                        v-if="event.unplaced"
                        :href="event.unplacedUrl"
                        class="text-sm text-text-muted underline underline-offset-4 hover:text-text"
                        data-test="seats-unplaced"
                    >
                        {{
                            $t('Still without a place: :count', {
                                count: String(event.unplaced),
                            })
                        }}
                    </Link>
                </section>
            </div>
        </template>
    </DashboardCard>
</template>
