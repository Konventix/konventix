<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import DashboardCard from '@/components/dashboard/DashboardCard.vue';
import { formatCalendarDate } from '@/lib/datetime';

/**
 * Compliance's card in the console dashboard's operator zone (step-5 §6):
 * the operator's open data-subject requests, how many are past their
 * statutory deadline, and the nearest deadline — a calendar day, printed
 * so the reader's zone cannot shift it. Registered by
 * `ComplianceServiceProvider::registerDashboardCards()`; the figures come
 * from `GET /admin/dashboard/compliance/subject-requests`.
 */
type SubjectRequests = Konventix.Compliance.Data.SubjectRequestsCardData;

withDefaults(
    defineProps<{
        endpoint: string;
        period: string;
        live?: boolean;
    }>(),
    { live: false },
);

// The card has no empty state of its own (an empty queue is a figure), so
// the card's generic cannot infer the payload from `isEmpty`: type it here.
function figuresOf(data: unknown): SubjectRequests {
    return data as SubjectRequests;
}
</script>

<template>
    <DashboardCard
        :title="$t('Data requests')"
        :endpoint="endpoint"
        :period="period"
        :live="live"
    >
        <template #default="{ data: figures }">
            <div class="flex flex-col gap-2">
                <p
                    class="text-3xl font-semibold text-text tabular-nums"
                    data-test="subject-requests-open"
                >
                    {{ figuresOf(figures).open }}
                </p>
                <p class="text-sm text-text-muted">
                    {{ $t('open requests') }}
                </p>
                <p
                    v-if="figuresOf(figures).overdue > 0"
                    class="text-sm font-medium text-danger"
                    data-test="subject-requests-overdue"
                >
                    {{
                        $t(':count past their deadline', {
                            count: String(figuresOf(figures).overdue),
                        })
                    }}
                </p>
                <p
                    v-if="figuresOf(figures).nearestDeadline"
                    class="text-sm text-text"
                    data-test="subject-requests-nearest"
                >
                    {{
                        $t('Next deadline: :date', {
                            date: formatCalendarDate(
                                figuresOf(figures).nearestDeadline,
                                {
                                    dateStyle: 'medium',
                                },
                            ),
                        })
                    }}
                </p>
                <Link
                    :href="figuresOf(figures).url"
                    class="text-sm font-medium text-accent underline-offset-4 hover:underline"
                >
                    {{ $t('Open the queue') }}
                </Link>
            </div>
        </template>
    </DashboardCard>
</template>
