<script setup lang="ts">
import { trans } from 'laravel-vue-i18n';
import ProgressList from '@/components/charts/ProgressList.vue';
import DashboardCard from '@/components/dashboard/DashboardCard.vue';

/**
 * Messaging's card in the console dashboard's operator zone (step-5 R70):
 * the sending budgets behind every brand of the operator — the shared
 * budget once with its brands named, plus one budget per brand with its own
 * mail transport — the current hour and today against their limits.
 * Registered by `MessagingServiceProvider::registerDashboardCards()`; the
 * figures come from `GET /admin/dashboard/messaging/mail-quota`. "Today" of
 * a shared budget is a UTC day (MailQuota).
 */
type MailQuota = Konventix.Messaging.Data.MailQuotaCardData;
type Budget = Konventix.Messaging.Data.MailQuotaBudgetData;

withDefaults(
    defineProps<{
        endpoint: string;
        period: string;
        live?: boolean;
    }>(),
    { live: false },
);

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

function noBudgets(data: MailQuota): boolean {
    return data.budgets.length === 0;
}
</script>

<template>
    <DashboardCard
        :title="$t('Mail budgets')"
        :endpoint="endpoint"
        :period="period"
        :live="live"
        :is-empty="noBudgets"
        :empty-text="$t('No sending budget.')"
    >
        <template #default="{ data }">
            <div class="flex flex-col gap-3">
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
                        :empty-text="$t('No sending budget.')"
                        :table-label="$t('Show as table')"
                    />
                </div>
            </div>
        </template>
    </DashboardCard>
</template>
