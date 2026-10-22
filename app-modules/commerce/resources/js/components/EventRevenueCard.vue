<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { computed, onMounted, ref, watch } from 'vue';
import StatCard from '@/components/admin/StatCard.vue';
import { Button } from '@/components/ui/button';
import { Skeleton } from '@/components/ui/skeleton';
import { formatMoney } from '@/lib/money';
import { index as pickupsIndex } from '@/routes/admin/events/pickups';
import { index as posIndex } from '@/routes/admin/events/pos';
import { index as ordersIndex } from '@/routes/admin/orders';

/**
 * Commerce's contribution to the Event admin dashboard's
 * `event.admin.dashboard` slot, registered by
 * `CommerceServiceProvider::registerSlots()` (#92). Fetches its own numbers
 * from `GET /admin/events/{event}/commerce-stats`; the Event dashboard never
 * reads Commerce data. Without `commerce.view-orders` the endpoint answers
 * 403 and the card renders nothing at all.
 */
type PaidRow = {
    currency: string;
    gross: string;
    count: number;
    refunded: string;
};

type OpenRow = {
    provider: string;
    providerLabel: string;
    currency: string;
    count: number;
    gross: string;
};

type ReversedRow = {
    currency: string;
    count: number;
    gross: string;
};

type CommerceStats = {
    paid: PaidRow[];
    open: OpenRow[];
    reversed?: ReversedRow[];
    canBook: boolean;
    /** F5d: may hand over pickup orders (`commerce.manage-products`). */
    canHandOver?: boolean;
    /** F5d: paid orders of the event with goods to collect. */
    pickupOrders?: number;
};

const props = defineProps<{
    eventId: string;
    refreshToken?: number;
}>();

const stats = ref<CommerceStats | null>(null);
const loading = ref(true);
const forbidden = ref(false);
const failed = ref(false);

const empty = computed(
    () =>
        stats.value !== null &&
        !stats.value.paid.length &&
        !stats.value.open.length &&
        !(stats.value.reversed ?? []).length,
);

const openProviders = computed(() => [
    ...new Set((stats.value?.open ?? []).map((row) => row.provider)),
]);

function awaitingUrl(provider?: string): string {
    return ordersIndex({
        query: {
            view: 'awaiting-settlement',
            ...(provider ? { provider } : {}),
            event: props.eventId,
        },
    }).url;
}

async function load(): Promise<void> {
    loading.value = true;
    failed.value = false;

    try {
        const response = await fetch(
            `/admin/events/${props.eventId}/commerce-stats`,
            { headers: { Accept: 'application/json' } },
        );

        forbidden.value = response.status === 403;
        failed.value = !response.ok && !forbidden.value;
        stats.value = response.ok ? await response.json() : null;
    } catch {
        failed.value = true;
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
</script>

<template>
    <div
        v-if="!forbidden"
        class="col-span-full flex flex-col gap-4 lg:col-span-2"
    >
        <h2 class="text-lg font-semibold text-text">
            {{ $t('Revenue & open payments') }}
        </h2>

        <div v-if="loading" class="grid grid-cols-2 gap-4">
            <Skeleton v-for="i in 2" :key="i" class="h-24 w-full" />
        </div>

        <template v-else-if="stats">
            <p v-if="empty" class="text-sm text-text-muted">
                {{ $t('No orders for this event yet.') }}
            </p>

            <template v-else>
                <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                    <StatCard
                        v-for="row in stats.paid"
                        :key="`paid-${row.currency}`"
                        :title="$t('Paid, gross') + ` (${row.currency})`"
                        :value="formatMoney(row.gross, row.currency)"
                        :subtext="
                            (row.count === 1
                                ? $t('1 order')
                                : $t(':count orders', {
                                      count: String(row.count),
                                  })) +
                            (Number(row.refunded) > 0
                                ? ' · ' +
                                  $t('of which refunded: :amount', {
                                      amount: formatMoney(
                                          row.refunded,
                                          row.currency,
                                      ),
                                  })
                                : '')
                        "
                    />
                    <StatCard
                        v-for="row in stats.open"
                        :key="`open-${row.provider}-${row.currency}`"
                        :title="
                            $t('Open: :provider', {
                                provider: row.providerLabel,
                            }) + ` (${row.currency})`
                        "
                        :value="formatMoney(row.gross, row.currency)"
                        :subtext="
                            row.count === 1
                                ? $t('1 order')
                                : $t(':count orders', {
                                      count: String(row.count),
                                  })
                        "
                    />
                    <StatCard
                        v-for="row in stats.reversed ?? []"
                        :key="`reversed-${row.currency}`"
                        :title="
                            $t('Open: payment reversed') + ` (${row.currency})`
                        "
                        :value="formatMoney(row.gross, row.currency)"
                        :subtext="
                            row.count === 1
                                ? $t('1 order')
                                : $t(':count orders', {
                                      count: String(row.count),
                                  })
                        "
                        data-test="reversed-card"
                    />
                </div>
            </template>

            <div class="flex flex-wrap items-center justify-end gap-2">
                <Button
                    v-for="provider in openProviders"
                    :key="provider"
                    as-child
                    size="sm"
                    variant="outline"
                >
                    <Link
                        :href="awaitingUrl(provider)"
                        data-test="open-payments-link"
                        >{{
                            $t('Open payments: :provider', {
                                provider:
                                    stats.open.find(
                                        (row) => row.provider === provider,
                                    )?.providerLabel ?? provider,
                            })
                        }}</Link
                    >
                </Button>
                <Button
                    v-if="!openProviders.length"
                    as-child
                    size="sm"
                    variant="outline"
                >
                    <Link
                        :href="awaitingUrl()"
                        data-test="open-payments-link"
                        >{{ $t('Awaiting settlement') }}</Link
                    >
                </Button>
                <Button
                    v-if="stats.canHandOver && (stats.pickupOrders ?? 0) > 0"
                    as-child
                    size="sm"
                    variant="outline"
                >
                    <Link
                        :href="pickupsIndex({ event: eventId }).url"
                        data-test="pickups-link"
                        >{{
                            $t('Pickups (:count)', {
                                count: String(stats.pickupOrders),
                            })
                        }}</Link
                    >
                </Button>
                <Button v-if="stats.canBook" as-child size="sm">
                    <Link
                        :href="posIndex({ event: eventId }).url"
                        data-test="pos-link"
                        >{{ $t('Cash desk') }}</Link
                    >
                </Button>
            </div>

            <p class="text-xs text-text-muted">
                {{
                    $t(
                        'Orders spanning several events and orders with only products are not counted.',
                    )
                }}
            </p>
        </template>

        <p v-else-if="failed" class="text-sm text-danger">
            {{ $t('Could not load revenue figures.') }}
        </p>
    </div>
</template>
