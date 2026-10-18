<script setup lang="ts">
import BarChart from '@/components/charts/BarChart.vue';
import LineChart from '@/components/charts/LineChart.vue';
import { colourAt } from '@/components/charts/series';
import type { ChartPoint, ChartSeries } from '@/components/charts/series';
import DashboardCard from '@/components/dashboard/DashboardCard.vue';
import { formatCalendarDate } from '@/lib/datetime';

/**
 * Registration's card in the console dashboard's trends zone (#514):
 * confirmed tickets per day or week in the period — one line for one brand,
 * bars stacked by brand for "All brands" (more than five fold into
 * "Weitere"). Units, not registrations; a cancelled registration drops out.
 * Registered by `RegistrationServiceProvider::registerDashboardCards()`;
 * the figures come from `GET /admin/dashboard/registration/confirmed`.
 *
 * Bucket starts are calendar days in the dashboard's zone, printed with
 * `formatCalendarDate()` so the reader's zone cannot shift them.
 */
type Confirmed = Konventix.Registration.Data.ConfirmedTicketsCardData;

withDefaults(
    defineProps<{
        endpoint: string;
        period: string;
        live?: boolean;
    }>(),
    { live: false },
);

function bucketLabel(day: string): string {
    return formatCalendarDate(day, { day: 'numeric', month: 'short' });
}

function pointsOf(data: Confirmed, values: number[]): ChartPoint[] {
    return data.buckets.map((day, at) => ({
        label: bucketLabel(day),
        value: values[at] ?? 0,
    }));
}

function chartSeries(data: Confirmed): ChartSeries[] {
    return data.series.map((entry, index) => ({
        label: entry.brandName,
        colorIndex: colourAt(index),
        points: pointsOf(data, entry.values),
    }));
}

function nothingConfirmed(data: Confirmed): boolean {
    return data.total === 0;
}
</script>

<template>
    <DashboardCard
        :title="$t('Confirmed tickets')"
        :endpoint="endpoint"
        :period="period"
        :live="live"
        :is-empty="nothingConfirmed"
        :empty-text="$t('No ticket confirmed in this period.')"
    >
        <template #default="{ data }">
            <div class="flex flex-col gap-4">
                <p
                    class="text-3xl font-semibold text-text tabular-nums"
                    data-test="confirmed-total"
                >
                    {{ data.total }}
                </p>
                <LineChart
                    v-if="data.series.length === 1"
                    :points="pointsOf(data, data.series[0].values)"
                    :title="$t('Confirmed tickets')"
                    :value-label="$t('Confirmed tickets')"
                    :label-header="
                        data.bucket === 'week' ? $t('Week of') : $t('Date')
                    "
                    :empty-text="$t('No ticket confirmed in this period.')"
                    :table-label="$t('Show as table')"
                />
                <BarChart
                    v-else
                    :series="chartSeries(data)"
                    mode="stacked"
                    :title="$t('Confirmed tickets')"
                    :value-label="$t('Confirmed tickets')"
                    :label-header="
                        data.bucket === 'week' ? $t('Week of') : $t('Date')
                    "
                    :empty-text="$t('No ticket confirmed in this period.')"
                    :table-label="$t('Show as table')"
                />
            </div>
        </template>
    </DashboardCard>
</template>
