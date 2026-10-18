<script setup lang="ts">
import ProgressList from '@/components/charts/ProgressList.vue';
import DashboardCard from '@/components/dashboard/DashboardCard.vue';

/**
 * Admission's card in the console dashboard's next-event zone (#515): for
 * every selected brand whose next event is running, guests checked in on
 * the current event day against guest tickets — the event desk's own
 * figures, "checked in today" (a guest who stepped out still counts), not
 * "inside now". Registered by
 * `AdmissionServiceProvider::registerDashboardCards()`; the figures come
 * from `GET /admin/dashboard/admission/checked-in`, live.
 */
type CheckedIn = Konventix.Admission.Data.CheckedInCardData;
type CheckedInEvent = Konventix.Admission.Data.CheckedInEventData;

withDefaults(
    defineProps<{
        endpoint: string;
        period: string;
        live?: boolean;
    }>(),
    { live: false },
);

function label(data: CheckedIn, event: CheckedInEvent): string {
    return data.events.length > 1
        ? `${event.brandName}: ${event.eventName}`
        : event.eventName;
}

function items(data: CheckedIn) {
    return data.events.map((event) => ({
        label: label(data, event),
        value: event.checkedIn,
        max: event.guestTickets,
    }));
}

function nothingRunning(data: CheckedIn): boolean {
    return data.events.length === 0;
}
</script>

<template>
    <DashboardCard
        :title="$t('Checked in today')"
        :endpoint="endpoint"
        :period="period"
        :live="live"
        :is-empty="nothingRunning"
        :empty-text="$t('No event is running.')"
    >
        <template #default="{ data }">
            <div class="flex flex-col gap-2">
                <ProgressList
                    :items="items(data)"
                    :title="$t('Checked in today')"
                    :label-header="$t('Event')"
                    :value-header="$t('Checked in')"
                    :max-header="$t('Guest tickets')"
                    :empty-text="$t('No event is running.')"
                    :table-label="$t('Show as table')"
                />
                <p class="text-xs text-text-muted">
                    {{
                        $t(
                            'Guest tickets only; crew and revoked tickets are not counted.',
                        )
                    }}
                </p>
            </div>
        </template>
    </DashboardCard>
</template>
