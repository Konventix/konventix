<script setup lang="ts">
import LineChart from '@/components/charts/LineChart.vue';
import type { ChartPoint, ChartSeries } from '@/components/charts/series';
import DashboardCard from '@/components/dashboard/DashboardCard.vue';

/**
 * Registration's sales curve in the console dashboard's trends zone (#514,
 * step-2 addendum §4): for one picked brand, the cumulative confirmed
 * tickets of its next event (up to today) against the event before it, by
 * days before the start day — 0 is the start day, in the brand's zone; a
 * sale on or after the start counts on day 0. With "All brands" selected it
 * asks for one brand. Independent of the period. Registered by
 * `RegistrationServiceProvider::registerDashboardCards()`; the figures come
 * from `GET /admin/dashboard/registration/sales-curve`.
 */
type SalesCurve = Konventix.Registration.Data.SalesCurveCardData;

withDefaults(
    defineProps<{
        endpoint: string;
        period: string;
        live?: boolean;
    }>(),
    { live: false },
);

function pointsOf(data: SalesCurve, values: number[]): ChartPoint[] {
    return values.map((value, at) => ({
        label: String(data.days[at] ?? 0),
        value,
    }));
}

function chartSeries(data: SalesCurve): ChartSeries[] {
    const series: ChartSeries[] = [];

    if (data.next) {
        series.push({
            label: data.next.eventName,
            colorIndex: 1,
            points: pointsOf(data, data.next.cumulative),
        });
    }

    if (data.previous) {
        series.push({
            label: data.previous.eventName,
            colorIndex: 2,
            points: pointsOf(data, data.previous.cumulative),
        });
    }

    return series;
}

function noUpcomingEvent(data: SalesCurve): boolean {
    return data.brandPicked && data.next === null;
}
</script>

<template>
    <DashboardCard
        :title="$t('Sales curve')"
        :endpoint="endpoint"
        :period="period"
        :live="live"
        :is-empty="noUpcomingEvent"
        :empty-text="$t('No upcoming event.')"
    >
        <template #default="{ data }">
            <p
                v-if="!data.brandPicked"
                class="text-sm text-text-muted"
                data-test="sales-curve-pick-brand"
            >
                {{
                    $t(
                        'Pick a brand to compare its next event with the previous one.',
                    )
                }}
            </p>
            <div v-else-if="data.next" class="flex flex-col gap-4">
                <p
                    class="text-3xl font-semibold text-text tabular-nums"
                    data-test="sales-curve-total"
                >
                    {{ data.next.total }}
                </p>
                <LineChart
                    :series="chartSeries(data)"
                    :title="$t('Sales curve')"
                    :value-label="$t('Confirmed tickets')"
                    :label-header="$t('Days before start')"
                    :empty-text="$t('No upcoming event.')"
                    :table-label="$t('Show as table')"
                />
            </div>
        </template>
    </DashboardCard>
</template>
