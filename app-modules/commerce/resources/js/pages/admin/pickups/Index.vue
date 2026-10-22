<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';
import { ClipboardList, UserCheck, UserX } from '@lucide/vue';
import { trans } from 'laravel-vue-i18n';
import { computed, nextTick, onBeforeUnmount, ref, watch } from 'vue';
import AdminPageHeader from '@/components/admin/AdminPageHeader.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { usePollWhileVisible } from '@/composables/usePollWhileVisible';
import { formatDateTime } from '@/lib/datetime';
import {
    index as pickupsIndex,
    pickingList,
} from '@/routes/admin/events/pickups';
import PickupOrderPanel from '../../../components/admin/PickupOrderPanel.vue';
import { pickupFilterLabel, pickupProgressLabel } from '../../../lib/labels';
import { consoleQuery } from '../../../lib/pickupHandover';

/**
 * Abholungen (F5d, D-COM-23, D-COM-24, D-COM-31, D-COM-33): the pickup point
 * of one event, for a desktop or tablet at the counter. The list is the paid
 * orders with goods to collect — open ones first by default — found by pickup
 * code, buyer or order reference; the panel beside it is the one order being
 * served. The server does the searching, the filtering and the counting; this
 * page asks again every 15 s while it is visible and nothing is being sent, so
 * two counters see each other's handovers.
 */
const props = defineProps<{
    eventId: string;
    pickupPoint: Konventix.Commerce.Data.PickupPointStatusData;
    orders: Konventix.Commerce.Data.PickupOrderData[];
    selected: Konventix.Commerce.Data.PickupOrderData | null;
    counts: Konventix.Commerce.Data.PickupCountsData;
    truncated: boolean;
    status: Konventix.Commerce.Enums.PickupListFilter;
    search: string | null;
    limit: number;
}>();

const POLL_MS = 15000;
const FILTERS = ['open', 'paid', 'prepared', 'partial', 'done', 'all'] as const;

const searchText = ref(props.search ?? '');
const busy = ref(false);
const searchInput = ref<InstanceType<typeof Input> | null>(null);
const panelAnchor = ref<HTMLElement | null>(null);
const enabled = computed(() => !busy.value);

let searchTimer: ReturnType<typeof setTimeout> | undefined;

/** The search the server was last asked for, so a box set to it asks nothing. */
let sent = props.search ?? '';

// A reload that lands with another search (browser back, "next order") puts it
// in the box without sending it again.
watch(
    () => props.search,
    (value) => {
        sent = value ?? '';
        searchText.value = value ?? '';
    },
);

function visit(query: Record<string, string | number>): void {
    router.get(pickupsIndex(props.eventId).url, query, {
        preserveState: true,
        preserveScroll: true,
        replace: true,
    });
}

function applySearch(): void {
    clearTimeout(searchTimer);
    sent = searchText.value.trim();
    // A new search names its own order; the one that was open stays out of it.
    visit(consoleQuery({ status: props.status, search: searchText.value }));
}

watch(searchText, (value) => {
    if (value.trim() === sent) {
        return;
    }

    clearTimeout(searchTimer);
    searchTimer = setTimeout(applySearch, 300);
});

function chooseFilter(filter: string): void {
    visit(
        consoleQuery({
            status: filter,
            search: props.search,
            order: props.selected?.orderId,
        }),
    );
}

function orderHref(orderId: string): string {
    return pickupsIndex(props.eventId, {
        query: consoleQuery({
            status: props.status,
            search: props.search,
            order: orderId,
            limit: props.limit,
        }),
    }).url;
}

function showMore(): void {
    visit(
        consoleQuery({
            status: props.status,
            search: props.search,
            order: props.selected?.orderId,
            limit: props.limit + 50,
        }),
    );
}

function nextOrder(): void {
    clearTimeout(searchTimer);
    sent = '';
    searchText.value = '';
    visit(consoleQuery({ status: props.status, search: null }));
    void nextTick(() => {
        (searchInput.value?.$el as HTMLInputElement | undefined)?.focus();
    });
}

function refresh(): void {
    router.reload({
        only: [
            'pickupPoint',
            'orders',
            'selected',
            'counts',
            'truncated',
            'limit',
        ],
    });
}

usePollWhileVisible(POLL_MS, refresh, enabled);

// Below the two-column layout the panel sits under the list: when another order
// opens (a tap on a row, a code that matched), bring it into view.
watch(
    () => props.selected?.orderId,
    (id, previous) => {
        if (id === undefined || id === previous) {
            return;
        }

        void nextTick(() => {
            if (
                typeof window.matchMedia === 'function' &&
                !window.matchMedia('(min-width: 1024px)').matches
            ) {
                panelAnchor.value?.scrollIntoView({ block: 'start' });
            }
        });
    },
);

onBeforeUnmount(() => clearTimeout(searchTimer));

const progressClass: Record<string, string> = {
    paid: 'bg-warning/15 text-warning-contrast',
    prepared: 'bg-accent/15 text-accent',
    partial: 'bg-warning/15 text-warning-contrast',
    done: 'bg-success/15 text-success',
};

function countOf(filter: string): number {
    return props.counts[filter as keyof typeof props.counts] ?? 0;
}

function summary(order: Konventix.Commerce.Data.PickupOrderData): string {
    return order.lines
        .map((line) => `${line.quantity}× ${line.label}`)
        .join(', ');
}

const pickupPointText = computed(() => {
    if (props.pickupPoint.state === 'one') {
        return props.pickupPoint.names[0];
    }

    return props.pickupPoint.state === 'several'
        ? trans('Several pickup points: :names', {
              names: props.pickupPoint.names.join(', '),
          })
        : trans('No pickup point on the hall plan yet');
});
</script>

<template>
    <Head :title="$t('Pickups')" />

    <div class="flex flex-col gap-6">
        <AdminPageHeader
            :title="$t('Pickups')"
            :description="
                $t(
                    'Hand over what guests ordered in advance. Pickup point: :point',
                    {
                        point: pickupPointText,
                    },
                )
            "
        >
            <Button as-child variant="outline" class="min-h-11">
                <Link
                    :href="pickingList(eventId).url"
                    data-test="picking-list-link"
                >
                    <ClipboardList aria-hidden="true" />
                    {{ $t('Picking list') }}
                </Link>
            </Button>
        </AdminPageHeader>

        <p
            v-if="pickupPoint.state !== 'one'"
            role="status"
            class="text-sm text-warning-contrast"
            data-test="pickup-point-warning"
        >
            {{
                pickupPoint.state === 'several'
                    ? $t(
                          'This event has more than one pickup point on its hall plan; guests cannot order goods to collect until only one is left.',
                      )
                    : $t(
                          'This event has no pickup point on its hall plan; guests cannot order goods to collect until it has one.',
                      )
            }}
        </p>

        <form
            role="search"
            class="flex flex-col gap-3"
            @submit.prevent="applySearch"
        >
            <label for="pickup-search" class="text-sm font-medium text-text">
                {{ $t('Find an order') }}
            </label>
            <Input
                id="pickup-search"
                ref="searchInput"
                v-model="searchText"
                type="search"
                class="h-12 text-lg"
                autocomplete="off"
                data-test="pickup-search"
                :placeholder="
                    $t('Pickup code, name, e-mail or order reference…')
                "
            />
        </form>

        <div
            role="group"
            :aria-label="$t('Show orders')"
            class="flex flex-wrap gap-2"
            data-test="pickup-filters"
        >
            <Button
                v-for="filter in FILTERS"
                :key="filter"
                type="button"
                class="min-h-11"
                :variant="status === filter ? 'default' : 'outline'"
                :aria-pressed="status === filter"
                :data-test="`filter-${filter}`"
                @click="chooseFilter(filter)"
            >
                {{ pickupFilterLabel(filter) }}
                <span class="tabular-nums">({{ countOf(filter) }})</span>
            </Button>
        </div>
        <p class="-mt-3 text-xs text-text-muted">
            {{
                $t(
                    'Paid: still to pack. Prepared: packed and waiting for the guest. Open: everything with goods left to hand over.',
                )
            }}
        </p>

        <div
            class="grid grid-cols-1 items-start gap-6 lg:grid-cols-[minmax(0,2fr)_minmax(0,3fr)]"
        >
            <div class="flex min-w-0 flex-col gap-3">
                <p
                    v-if="orders.length === 0"
                    class="text-sm text-text-muted"
                    data-test="pickup-empty"
                >
                    {{
                        search
                            ? $t('No order matches your search.')
                            : counts.all === 0
                              ? $t(
                                    'Nobody has paid for goods to collect at this event yet.',
                                )
                              : $t('No order here. Pick another status above.')
                    }}
                </p>

                <ul
                    v-else
                    class="flex flex-col gap-2"
                    data-test="pickup-orders"
                >
                    <li v-for="order in orders" :key="order.orderId">
                        <Link
                            :href="orderHref(order.orderId)"
                            preserve-scroll
                            preserve-state
                            class="flex min-h-16 flex-col gap-1 rounded-lg border border-border bg-surface p-3 hover:bg-subtle focus-visible:ring-[3px] focus-visible:ring-ring/50 focus-visible:outline-none"
                            :class="
                                selected?.orderId === order.orderId
                                    ? 'border-accent ring-2 ring-accent/40'
                                    : ''
                            "
                            :aria-current="
                                selected?.orderId === order.orderId
                                    ? 'true'
                                    : undefined
                            "
                            :data-test="`order-${order.orderId}`"
                        >
                            <span
                                class="flex flex-wrap items-center justify-between gap-2"
                            >
                                <span
                                    class="min-w-0 font-medium break-words text-text"
                                    >{{
                                        order.buyerName ?? order.orderReference
                                    }}</span
                                >
                                <Badge
                                    variant="outline"
                                    :class="progressClass[order.progress]"
                                >
                                    {{ pickupProgressLabel(order.progress) }}
                                </Badge>
                            </span>
                            <span
                                class="flex flex-wrap items-center gap-x-2 text-sm text-text-muted"
                            >
                                <span class="font-mono">{{
                                    order.pickupCode
                                }}</span>
                                <span class="font-mono">{{
                                    order.orderReference
                                }}</span>
                                <span
                                    v-if="order.ticketCheckedIn !== null"
                                    class="inline-flex items-center gap-1"
                                >
                                    <UserCheck
                                        v-if="order.ticketCheckedIn"
                                        class="size-4"
                                        aria-hidden="true"
                                    />
                                    <UserX
                                        v-else
                                        class="size-4"
                                        aria-hidden="true"
                                    />
                                    {{
                                        order.ticketCheckedIn
                                            ? $t('Checked in')
                                            : $t('Not checked in')
                                    }}
                                </span>
                                <span v-if="order.paidAt">{{
                                    formatDateTime(order.paidAt)
                                }}</span>
                            </span>
                            <span class="text-sm break-words text-text-muted">{{
                                summary(order)
                            }}</span>
                        </Link>
                    </li>
                </ul>

                <div v-if="truncated" class="flex flex-wrap items-center gap-3">
                    <p class="text-sm text-text-muted">
                        {{
                            $t(
                                'More orders match. Narrow the search or show more.',
                            )
                        }}
                    </p>
                    <Button
                        type="button"
                        variant="outline"
                        class="min-h-11"
                        data-test="show-more"
                        @click="showMore"
                    >
                        {{ $t('Show more') }}
                    </Button>
                </div>
            </div>

            <div v-if="selected" ref="panelAnchor" class="min-w-0 scroll-mt-4">
                <PickupOrderPanel
                    :key="selected.orderId"
                    v-model:busy="busy"
                    :event-id="eventId"
                    :order="selected"
                    @next="nextOrder"
                />
            </div>
            <p
                v-else
                class="rounded-lg border border-dashed border-border p-6 text-sm text-text-muted"
                data-test="no-selection"
            >
                {{
                    $t(
                        'Choose an order from the list, or type or scan a pickup code.',
                    )
                }}
            </p>
        </div>
    </div>
</template>
