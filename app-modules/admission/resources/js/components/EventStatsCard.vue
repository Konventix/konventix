<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue';
import StatCard from '@/components/admin/StatCard.vue';
import SegmentBar from '@/components/charts/SegmentBar.vue';
import { Card, CardContent } from '@/components/ui/card';
import { Skeleton } from '@/components/ui/skeleton';

/**
 * Admission's contribution to the Event admin dashboard's
 * `event.admin.dashboard` slot, registered by
 * `AdmissionServiceProvider::registerSlots()`. Fetches its own numbers from
 * Admission's own admin endpoint (`GET /admin/events/{event}/admission-stats`)
 * — the Event dashboard controller never queries Admission's models (no
 * cross-module Eloquent imports).
 */
type AdmissionStats = {
    counts: Record<string, number>;
    total: number;
    checkedIn: number;
    issuedGuests: number;
};

const props = defineProps<{
    eventId: string;
    refreshToken?: number;
}>();

const stats = ref<AdmissionStats | null>(null);
const loading = ref(true);

async function load(): Promise<void> {
    loading.value = true;

    try {
        const response = await fetch(
            `/admin/events/${props.eventId}/admission-stats`,
            { headers: { Accept: 'application/json' } },
        );

        stats.value = response.ok ? await response.json() : null;
    } catch {
        stats.value = null;
    } finally {
        loading.value = false;
    }
}

onMounted(load);
watch(
    () => props.refreshToken,
    () => void load(),
);

const checkedInShare = computed(() => {
    const issued = stats.value?.issuedGuests ?? 0;

    return issued
        ? Math.round(((stats.value?.checkedIn ?? 0) / issued) * 100)
        : 0;
});
</script>

<template>
    <div class="col-span-full flex flex-col gap-4 lg:col-span-1">
        <h2 class="text-lg font-semibold text-text">
            {{ $t('Admissions') }}
        </h2>

        <div v-if="loading" class="grid grid-cols-2 gap-4">
            <Skeleton v-for="i in 2" :key="i" class="h-24 w-full" />
        </div>

        <template v-else-if="stats">
            <div class="grid grid-cols-2 gap-4">
                <StatCard
                    :title="$t('Issued')"
                    :value="stats.counts.issued ?? 0"
                    :subtext="
                        $t('of :total total', { total: String(stats.total) })
                    "
                />
                <StatCard
                    :title="$t('Assigned')"
                    :value="stats.counts.assigned ?? 0"
                />
            </div>

            <Card>
                <CardContent class="flex flex-col gap-3">
                    <div class="flex items-baseline justify-between gap-2">
                        <div class="text-sm font-medium text-text-muted">
                            {{ $t('Checked in / issued') }}
                        </div>
                        <div
                            class="text-2xl font-semibold text-text tabular-nums"
                            data-test="checked-in-figure"
                        >
                            {{ stats.checkedIn }} / {{ stats.issuedGuests }}
                            <span class="text-sm font-normal text-text-muted"
                                >({{ checkedInShare }}%)</span
                            >
                        </div>
                    </div>
                    <SegmentBar
                        :title="$t('Checked in / issued')"
                        :segments="[
                            {
                                label: $t('Checked in'),
                                value: stats.checkedIn,
                                color: 'var(--chart-2)',
                            },
                            {
                                label: $t('Not yet in'),
                                value: Math.max(
                                    0,
                                    stats.issuedGuests - stats.checkedIn,
                                ),
                                color: 'var(--chart-4)',
                            },
                        ]"
                    />
                    <p class="text-xs text-text-muted">
                        {{
                            $t(
                                'Guest tickets only; crew and revoked tickets are not counted.',
                            )
                        }}
                    </p>
                </CardContent>
            </Card>
        </template>

        <p v-else class="text-sm text-danger">
            {{ $t('Could not load admission stats.') }}
        </p>
    </div>
</template>
