<script setup lang="ts">
import ProgressList from '@/components/charts/ProgressList.vue';
import DashboardCard from '@/components/dashboard/DashboardCard.vue';
import { rowTicketFiguresText } from '../../lib/rowTicketFigures';

/**
 * Registration's card in the console dashboard's next-event zone (#514):
 * per selected brand its next event — the running one, else the published
 * one ending soonest (Event's `EventTimeline`) — with every ticket type's
 * units sold (submitted, approved, confirmed: what holds a quota unit)
 * against its tightest quota (a row ticket's in seats); a type without a quota has no ceiling. No
 * event-wide total: a quota shared by two types would count twice.
 * Registered by `RegistrationServiceProvider::registerDashboardCards()`;
 * the figures come from `GET /admin/dashboard/registration/tickets`, live.
 */
type Tickets = Konventix.Registration.Data.TicketsCardData;
type TicketsEvent = Konventix.Registration.Data.TicketsEventData;

withDefaults(
    defineProps<{
        endpoint: string;
        period: string;
        live?: boolean;
    }>(),
    { live: false },
);

/**
 * A row ticket type (#611, D-REG-28) names its rows, people and seats in its
 * label — "Clan row (1 row · 6 people · 10 seats)" — and its bar counts the
 * seats, the units its quota holds.
 */
function items(event: TicketsEvent) {
    return event.types.map((type) => ({
        label: type.row
            ? `${type.name} (${rowTicketFiguresText(type.row)})`
            : type.name,
        value: type.sold,
        max: type.capacity,
    }));
}

function noEvent(data: Tickets): boolean {
    return data.events.length === 0;
}
</script>

<template>
    <DashboardCard
        :title="$t('Tickets of the next event')"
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
                    data-test="tickets-event"
                >
                    <div class="flex items-baseline justify-between gap-2">
                        <h4 class="text-sm font-medium text-text">
                            {{ event.eventName }}
                        </h4>
                        <span
                            v-if="event.running"
                            class="text-xs text-text-muted"
                            data-test="tickets-running"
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
                    <ProgressList
                        :items="items(event)"
                        :title="event.eventName"
                        :label-header="$t('Registration type')"
                        :value-header="$t('Sold')"
                        :max-header="$t('Capacity')"
                        :unlimited-text="$t('Unlimited')"
                        :empty-text="$t('No registration types yet.')"
                        :table-label="$t('Show as table')"
                    />
                </section>
            </div>
        </template>
    </DashboardCard>
</template>
