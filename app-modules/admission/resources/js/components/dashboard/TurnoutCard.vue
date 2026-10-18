<script setup lang="ts">
import { trans } from 'laravel-vue-i18n';
import BarChart from '@/components/charts/BarChart.vue';
import type { ChartSeries } from '@/components/charts/series';
import DashboardCard from '@/components/dashboard/DashboardCard.vue';

/**
 * Admission's turnout card in the console dashboard's trends zone (#515,
 * step-2 addendum §4): one pair of bars per event that ended in the period —
 * guests with any standing check-in beside the guest tickets — ordered by
 * end; the brand joins the event's name when several brands appear.
 * Registered by `AdmissionServiceProvider::registerDashboardCards()`; the
 * figures come from `GET /admin/dashboard/admission/turnout`.
 */
type Turnout = Konventix.Admission.Data.TurnoutCardData;
type TurnoutEvent = Konventix.Admission.Data.TurnoutEventData;

withDefaults(
    defineProps<{
        endpoint: string;
        period: string;
        live?: boolean;
    }>(),
    { live: false },
);

function label(data: Turnout, event: TurnoutEvent): string {
    const brands = new Set(data.events.map((entry) => entry.brandId));

    return brands.size > 1
        ? `${event.brandName}: ${event.eventName}`
        : event.eventName;
}

function chartSeries(data: Turnout): ChartSeries[] {
    return [
        {
            label: trans('Checked in'),
            colorIndex: 1,
            points: data.events.map((event) => ({
                label: label(data, event),
                value: event.checkedIn,
            })),
        },
        {
            label: trans('Guest tickets'),
            colorIndex: 2,
            points: data.events.map((event) => ({
                label: label(data, event),
                value: event.guestTickets,
            })),
        },
    ];
}

function noEvent(data: Turnout): boolean {
    return data.events.length === 0;
}
</script>

<template>
    <DashboardCard
        :title="$t('Turnout per event')"
        :endpoint="endpoint"
        :period="period"
        :live="live"
        :is-empty="noEvent"
        :empty-text="$t('No event ended in this period.')"
    >
        <template #default="{ data }">
            <div class="flex flex-col gap-4">
                <p
                    class="text-3xl font-semibold text-text tabular-nums"
                    data-test="turnout-total"
                >
                    {{ data.checkedIn }} / {{ data.guestTickets }}
                </p>
                <BarChart
                    :series="chartSeries(data)"
                    mode="grouped"
                    :title="$t('Turnout per event')"
                    :value-label="$t('Checked in')"
                    :label-header="$t('Event')"
                    :empty-text="$t('No event ended in this period.')"
                    :table-label="$t('Show as table')"
                />
            </div>
        </template>
    </DashboardCard>
</template>
