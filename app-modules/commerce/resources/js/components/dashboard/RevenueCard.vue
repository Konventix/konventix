<script setup lang="ts">
import { trans } from 'laravel-vue-i18n';
import LineChart from '@/components/charts/LineChart.vue';
import type { ChartSeries } from '@/components/charts/series';
import DashboardCard from '@/components/dashboard/DashboardCard.vue';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import { formatCalendarDate } from '@/lib/datetime';
import { formatMoney } from '@/lib/money';

/**
 * Commerce's card in the console dashboard's trends zone (step-5 §6, R71):
 * per currency — never summed across currencies — paid revenue and refunds
 * per bucket as two lines, the totals paid / refunded / open, and with
 * several brands a per-brand table. Totals are the server's decimal strings
 * printed with `formatMoney()`; the chart's numbers only draw the lines.
 */
type Revenue = Konventix.Commerce.Data.RevenueCardData;
type CurrencyBlock = Konventix.Commerce.Data.RevenueCurrencyData;

withDefaults(
    defineProps<{
        endpoint: string;
        period: string;
        live?: boolean;
    }>(),
    { live: false },
);

function series(data: Revenue, block: CurrencyBlock): ChartSeries[] {
    const points = (values: number[]) =>
        data.buckets.map((day, at) => ({
            label: formatCalendarDate(day, { day: 'numeric', month: 'short' }),
            value: values[at] ?? 0,
        }));

    return [
        { label: trans('Paid'), colorIndex: 1, points: points(block.paid) },
        {
            label: trans('Refunded'),
            colorIndex: 2,
            points: points(block.refunded),
        },
    ];
}

function nothingToShow(data: Revenue): boolean {
    return data.currencies.length === 0;
}
</script>

<template>
    <DashboardCard
        :title="$t('Revenue')"
        :endpoint="endpoint"
        :period="period"
        :live="live"
        :is-empty="nothingToShow"
        :empty-text="$t('No payments in this period.')"
    >
        <template #default="{ data }">
            <div class="flex flex-col gap-6">
                <section
                    v-for="block in data.currencies"
                    :key="block.currency"
                    class="flex flex-col gap-3"
                    data-test="revenue-currency"
                >
                    <dl class="grid grid-cols-1 gap-2 text-sm sm:grid-cols-3">
                        <div>
                            <dt class="text-text-muted">{{ $t('Paid') }}</dt>
                            <dd
                                class="font-semibold tabular-nums"
                                data-test="revenue-paid"
                            >
                                {{
                                    formatMoney(block.totalPaid, block.currency)
                                }}
                            </dd>
                        </div>
                        <div>
                            <dt class="text-text-muted">
                                {{ $t('Refunded') }}
                            </dt>
                            <dd class="font-semibold tabular-nums">
                                {{
                                    formatMoney(
                                        block.totalRefunded,
                                        block.currency,
                                    )
                                }}
                            </dd>
                        </div>
                        <div>
                            <dt class="text-text-muted">{{ $t('Open') }}</dt>
                            <dd class="font-semibold tabular-nums">
                                {{ formatMoney(block.open, block.currency) }}
                            </dd>
                        </div>
                    </dl>
                    <LineChart
                        :series="series(data, block)"
                        :title="
                            $t('Revenue in :currency', {
                                currency: block.currency,
                            })
                        "
                        :value-label="block.currency"
                        :label-header="
                            data.bucket === 'week' ? $t('Week of') : $t('Date')
                        "
                        :empty-text="$t('No payments in this period.')"
                        :table-label="$t('Show as table')"
                    />
                    <Table
                        v-if="block.breakdown.length > 1"
                        data-test="revenue-breakdown"
                    >
                        <TableHeader>
                            <TableRow>
                                <TableHead>{{ $t('Brand') }}</TableHead>
                                <TableHead align="right">{{
                                    $t('Paid')
                                }}</TableHead>
                                <TableHead align="right">{{
                                    $t('Refunded')
                                }}</TableHead>
                                <TableHead align="right">{{
                                    $t('Open')
                                }}</TableHead>
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            <TableRow
                                v-for="row in block.breakdown"
                                :key="row.brandId"
                            >
                                <TableCell>{{ row.brandName }}</TableCell>
                                <TableCell align="right" class="tabular-nums">{{
                                    formatMoney(row.paid, block.currency)
                                }}</TableCell>
                                <TableCell align="right" class="tabular-nums">{{
                                    formatMoney(row.refunded, block.currency)
                                }}</TableCell>
                                <TableCell align="right" class="tabular-nums">{{
                                    formatMoney(row.open, block.currency)
                                }}</TableCell>
                            </TableRow>
                        </TableBody>
                    </Table>
                </section>
            </div>
        </template>
    </DashboardCard>
</template>
