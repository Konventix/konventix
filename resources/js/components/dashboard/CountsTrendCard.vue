<script setup lang="ts">
import BarChart from '@/components/charts/BarChart.vue';
import LineChart from '@/components/charts/LineChart.vue';
import { colourAt } from '@/components/charts/series';
import type { ChartPoint, ChartSeries } from '@/components/charts/series';
import DashboardCard from '@/components/dashboard/DashboardCard.vue';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableNumber,
    TableRow,
} from '@/components/ui/table';
import { formatCalendarDate } from '@/lib/datetime';

/**
 * The shared count-trend card (step-5 Task 5): rows per bucket of the
 * period — one line for one brand, bars stacked by brand for several (more
 * than five fold into "Others") — the total, and a per-brand table when
 * there are several brands or an extra figure. Module cards wrap it with
 * their own wording (Identity's new members, Gallery's uploads,
 * Community's posts). Bucket starts are calendar days in the dashboard's
 * zone, printed with `formatCalendarDate()` so the reader's zone cannot
 * shift them.
 */
type Counts = Konventix.Platform.Data.DashboardCountsCardData;

withDefaults(
    defineProps<{
        endpoint: string;
        period: string;
        live?: boolean;
        title: string;
        valueLabel: string;
        emptyText: string;
        extraLabel?: string | null;
    }>(),
    { live: false, extraLabel: null },
);

function bucketLabel(day: string): string {
    return formatCalendarDate(day, { day: 'numeric', month: 'short' });
}

function pointsOf(data: Counts, values: number[]): ChartPoint[] {
    return data.buckets.map((day, at) => ({
        label: bucketLabel(day),
        value: values[at] ?? 0,
    }));
}

function chartSeries(data: Counts): ChartSeries[] {
    return data.series.map((entry, index) => ({
        label: entry.brandName,
        colorIndex: colourAt(index),
        points: pointsOf(data, entry.values),
    }));
}

function nothingToShow(data: Counts): boolean {
    return (
        data.total === 0 &&
        data.breakdown.every((row) => (row.extra ?? 0) === 0)
    );
}
</script>

<template>
    <DashboardCard
        :title="title"
        :endpoint="endpoint"
        :period="period"
        :live="live"
        :is-empty="nothingToShow"
        :empty-text="emptyText"
    >
        <template #default="{ data }">
            <div class="flex flex-col gap-4">
                <p
                    class="text-3xl font-semibold text-text tabular-nums"
                    data-test="counts-total"
                >
                    {{ data.total }}
                </p>

                <LineChart
                    v-if="data.total > 0 && data.series.length === 1"
                    :points="pointsOf(data, data.series[0].values)"
                    :title="title"
                    :value-label="valueLabel"
                    :label-header="
                        data.bucket === 'week' ? $t('Week of') : $t('Date')
                    "
                    :empty-text="emptyText"
                    :table-label="$t('Show as table')"
                />
                <BarChart
                    v-else-if="data.total > 0"
                    :series="chartSeries(data)"
                    mode="stacked"
                    :title="title"
                    :value-label="valueLabel"
                    :label-header="
                        data.bucket === 'week' ? $t('Week of') : $t('Date')
                    "
                    :empty-text="emptyText"
                    :table-label="$t('Show as table')"
                />

                <Table
                    v-if="data.breakdown.length > 1 || extraLabel"
                    data-test="counts-breakdown"
                >
                    <TableHeader>
                        <TableRow>
                            <TableHead>{{ $t('Brand') }}</TableHead>
                            <TableHead align="right">{{
                                valueLabel
                            }}</TableHead>
                            <TableHead v-if="extraLabel" align="right">{{
                                extraLabel
                            }}</TableHead>
                        </TableRow>
                    </TableHeader>
                    <TableBody>
                        <TableRow
                            v-for="row in data.breakdown"
                            :key="row.brandId"
                            data-test="counts-row"
                        >
                            <TableCell>{{ row.brandName }}</TableCell>
                            <TableCell align="right"
                                ><TableNumber :value="row.count"
                            /></TableCell>
                            <TableCell v-if="extraLabel" align="right"
                                ><TableNumber :value="row.extra ?? 0"
                            /></TableCell>
                        </TableRow>
                    </TableBody>
                </Table>
            </div>
        </template>
    </DashboardCard>
</template>
