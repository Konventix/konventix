<script setup lang="ts">
import { trans } from 'laravel-vue-i18n';
import BarChart from '@/components/charts/BarChart.vue';
import LineChart from '@/components/charts/LineChart.vue';
import ProgressList from '@/components/charts/ProgressList.vue';
import { colourAt } from '@/components/charts/series';
import type { ChartPoint, ChartSeries } from '@/components/charts/series';
import DashboardCard from '@/components/dashboard/DashboardCard.vue';
import { formatCalendarDate } from '@/lib/datetime';

/**
 * Messaging's card in the console dashboard's community zone (#504):
 * how much mail left the transport in the period — one line for one brand,
 * bars stacked by brand for "All brands" (more than five fold into
 * "Weitere") — and the sending budgets behind the selected brands, the
 * current hour and today against their limits. Registered by
 * `MessagingServiceProvider::registerDashboardCards()`; the figures come
 * from `GET /admin/dashboard/messaging/mails-sent`.
 *
 * Bucket starts are calendar days in the dashboard's zone, printed with
 * `formatCalendarDate()` so the reader's zone cannot shift them. "Today" of
 * a shared budget is a UTC day (MailQuota).
 */
type MailsSent = Konventix.Messaging.Data.MailsSentCardData;
type Budget = Konventix.Messaging.Data.MailQuotaBudgetData;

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

function pointsOf(data: MailsSent, values: number[]): ChartPoint[] {
    return data.buckets.map((day, at) => ({
        label: bucketLabel(day),
        value: values[at] ?? 0,
    }));
}

function chartSeries(data: MailsSent): ChartSeries[] {
    return data.series.map((entry, index) => ({
        label: entry.brandName,
        colorIndex: colourAt(index),
        points: pointsOf(data, entry.values),
    }));
}

function budgetItems(budget: Budget) {
    return [
        {
            label: trans('This hour'),
            value: budget.hourUsed,
            max: budget.hourLimit,
        },
        { label: trans('Today'), value: budget.dayUsed, max: budget.dayLimit },
    ];
}

// Nothing at all to show only without budgets: a quiet period still has
// limits worth seeing.
function nothingToShow(data: MailsSent): boolean {
    return data.total === 0 && data.budgets.length === 0;
}
</script>

<template>
    <DashboardCard
        :title="$t('Mails sent')"
        :endpoint="endpoint"
        :period="period"
        :live="live"
        :is-empty="nothingToShow"
        :empty-text="$t('No mail sent in this period.')"
    >
        <template #default="{ data }">
            <div class="flex flex-col gap-4">
                <p
                    class="text-3xl font-semibold text-text tabular-nums"
                    data-test="mails-sent-total"
                >
                    {{ data.total }}
                </p>

                <template v-if="data.total > 0">
                    <LineChart
                        v-if="data.series.length === 1"
                        :points="pointsOf(data, data.series[0].values)"
                        :title="$t('Mails sent')"
                        :value-label="$t('Mails sent')"
                        :label-header="
                            data.bucket === 'week' ? $t('Week of') : $t('Date')
                        "
                        :empty-text="$t('No mail sent in this period.')"
                        :table-label="$t('Show as table')"
                    />
                    <BarChart
                        v-else
                        :series="chartSeries(data)"
                        mode="stacked"
                        :title="$t('Mails sent')"
                        :value-label="$t('Mails sent')"
                        :label-header="
                            data.bucket === 'week' ? $t('Week of') : $t('Date')
                        "
                        :empty-text="$t('No mail sent in this period.')"
                        :table-label="$t('Show as table')"
                    />
                </template>
                <p v-else class="text-sm text-text-muted">
                    {{ $t('No mail sent in this period.') }}
                </p>

                <div v-if="data.budgets.length" class="flex flex-col gap-3">
                    <h4 class="text-sm font-medium text-text">
                        {{ $t('Sending budget') }}
                    </h4>
                    <div
                        v-for="budget in data.budgets"
                        :key="budget.key"
                        class="flex flex-col gap-1"
                        data-test="mail-budget"
                    >
                        <p class="text-sm text-text">{{ budget.label }}</p>
                        <p v-if="budget.shared" class="text-xs text-text-muted">
                            {{
                                $t('Used by :brands', {
                                    brands: budget.brandNames.join(', '),
                                })
                            }}
                        </p>
                        <ProgressList
                            :items="budgetItems(budget)"
                            :title="budget.label"
                            :label-header="$t('Window')"
                            :value-header="$t('Sent')"
                            :max-header="$t('Limit')"
                            :empty-text="$t('No mail sent in this period.')"
                            :table-label="$t('Show as table')"
                        />
                    </div>
                </div>
            </div>
        </template>
    </DashboardCard>
</template>
