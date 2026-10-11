<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import AdminPageHeader from '@/components/admin/AdminPageHeader.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { formatMoney } from '@/lib/money';
import { index as attendeesIndex } from '@/routes/admin/events/attendees';
import { checkIn as scannerIndex } from '@/routes/admin/events/entrance';
import { book, index as posIndex, status } from '@/routes/admin/events/pos';
import CancelUncollectedDialog from '../../../components/admin/CancelUncollectedDialog.vue';

/**
 * Kasse (#360, ADR-0018): the door cash desk. Every row is an order that
 * waits for money at the door (or one whose payment was reversed). "Bar" and
 * "Karte (SumUp)" book the whole amount; the row then shows "confirming" and
 * asks the server every 2 s, for at most 30 s, whether the ticket has been
 * issued. After 30 s the payment stays booked and the row points to the
 * attendee list.
 */
type PosOrder = {
    id: string;
    reference: string;
    buyerName: string | null;
    email: string | null;
    currency: string;
    totalGross: string;
    reversed: boolean;
};

type Booked = {
    order: PosOrder;
    state: 'confirming' | 'ready' | 'timeout';
    tickets: string[];
    startedAt: number;
};

const POLL_MS = 2000;
const POLL_LIMIT_MS = 30000;
const REFERENCE_PATTERN = /^[A-Za-z0-9]{4,12}$/;

const props = defineProps<{
    event: { id: string };
    orders: PosOrder[];
    truncated: boolean;
    filters: { search: string | null };
    canCancelUncollected: boolean;
}>();

const search = ref(props.filters.search ?? '');
const booked = ref<Record<string, Booked>>({});
const busy = ref<string | null>(null);
const errors = ref<Record<string, string>>({});
const cardFor = ref<string | null>(null);
const reference = ref('');
const cancelOpen = ref(false);

const open = computed(() =>
    props.orders.filter((order) => booked.value[order.id] === undefined),
);
const bookedRows = computed(() => Object.values(booked.value));

let searchTimer: ReturnType<typeof setTimeout> | undefined;

watch(search, (value) => {
    clearTimeout(searchTimer);
    searchTimer = setTimeout(() => {
        router.get(
            posIndex(props.event.id).url,
            { search: value.trim() === '' ? undefined : value.trim() },
            { preserveState: true, preserveScroll: true, replace: true },
        );
    }, 300);
});

const referenceInvalid = computed(
    () => reference.value !== '' && !REFERENCE_PATTERN.test(reference.value),
);

function startCard(order: PosOrder): void {
    cardFor.value = cardFor.value === order.id ? null : order.id;
    reference.value = '';
}

function pay(order: PosOrder, method: 'cash' | 'card_terminal'): void {
    if (method === 'card_terminal' && referenceInvalid.value) {
        return;
    }

    busy.value = order.id;
    delete errors.value[order.id];

    router.post(
        book({ event: props.event.id, order: order.id }).url,
        {
            method,
            reference:
                method === 'card_terminal' && reference.value !== ''
                    ? reference.value
                    : null,
        },
        {
            preserveScroll: true,
            preserveState: true,
            onSuccess: () => {
                booked.value[order.id] = {
                    order,
                    state: 'confirming',
                    tickets: [],
                    startedAt: Date.now(),
                };
                cardFor.value = null;
                reference.value = '';
                startPolling();
            },
            onError: (bag) => {
                errors.value[order.id] =
                    bag.order ?? bag.reference ?? bag.method ?? '';
            },
            onFinish: () => {
                busy.value = null;
            },
        },
    );
}

let timer: ReturnType<typeof setInterval> | undefined;

function startPolling(): void {
    if (timer === undefined) {
        timer = setInterval(() => void poll(), POLL_MS);
    }
}

async function poll(): Promise<void> {
    const pending = bookedRows.value.filter(
        (row) => row.state === 'confirming',
    );

    if (pending.length === 0) {
        clearInterval(timer);
        timer = undefined;

        return;
    }

    await Promise.all(
        pending.map(async (row) => {
            try {
                const response = await fetch(
                    status({ event: props.event.id, order: row.order.id }).url,
                    {
                        headers: { Accept: 'application/json' },
                        credentials: 'same-origin',
                    },
                );

                if (response.ok) {
                    const body = await response.json();

                    if (body.ready) {
                        row.tickets = body.tickets.map(
                            (ticket: { reference: string }) => ticket.reference,
                        );
                        row.state = 'ready';

                        return;
                    }
                }
            } catch {
                // The next tick asks again.
            }

            if (Date.now() - row.startedAt >= POLL_LIMIT_MS) {
                row.state = 'timeout';
            }
        }),
    );
}

onBeforeUnmount(() => {
    clearInterval(timer);
    clearTimeout(searchTimer);
});
</script>

<template>
    <Head :title="$t('Cash desk')" />

    <div class="flex flex-col gap-6">
        <AdminPageHeader
            :title="$t('Cash desk')"
            :description="$t('Take the money of orders that wait at the door')"
        >
            <Button
                v-if="canCancelUncollected"
                variant="outline"
                data-test="cancel-uncollected"
                @click="cancelOpen = true"
            >
                {{ $t('Cancel all uncollected on-site orders') }}
            </Button>
        </AdminPageHeader>

        <Input
            v-model="search"
            type="search"
            data-test="pos-search"
            :aria-label="$t('Search')"
            :placeholder="
                $t('Name, order reference, registration number or email…')
            "
        />

        <ul v-if="bookedRows.length > 0" class="flex flex-col gap-2">
            <li
                v-for="row in bookedRows"
                :key="row.order.id"
                class="rounded-lg border border-border p-4"
                :data-test="`booked-${row.order.id}`"
            >
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <span class="font-medium">{{
                        row.order.buyerName ?? row.order.reference
                    }}</span>
                    <span>{{
                        formatMoney(row.order.totalGross, row.order.currency)
                    }}</span>
                </div>
                <p
                    v-if="row.state === 'confirming'"
                    class="mt-2 text-sm text-text-muted"
                    role="status"
                >
                    {{ $t('Payment booked, confirming …') }}
                </p>
                <div
                    v-else-if="row.state === 'ready'"
                    class="mt-2 flex flex-wrap items-center gap-3 text-sm"
                >
                    <span class="text-success">{{
                        $t('Ticket :reference', {
                            reference: row.tickets.join(', '),
                        })
                    }}</span>
                    <Link :href="scannerIndex(event.id).url" class="underline">
                        {{ $t('On to the scanner') }}
                    </Link>
                </div>
                <p v-else class="mt-2 text-sm text-text-muted">
                    {{
                        $t(
                            'The payment is booked, but the ticket is not here yet. Look it up in the attendee list.',
                        )
                    }}
                    <Link
                        :href="attendeesIndex(event.id).url"
                        class="underline"
                    >
                        {{ $t('Attendees') }}
                    </Link>
                </p>
            </li>
        </ul>

        <p v-if="open.length === 0" class="text-sm text-text-muted">
            {{
                filters.search
                    ? $t('No open order matches your search.')
                    : $t(
                          'No order is waiting for money. Walk-ins without an order come with a later release.',
                      )
            }}
        </p>

        <ul v-else class="flex flex-col gap-2" data-test="pos-orders">
            <li
                v-for="order in open"
                :key="order.id"
                class="rounded-lg border border-border p-4"
                :data-test="`order-${order.id}`"
            >
                <div class="flex flex-wrap items-center justify-between gap-3">
                    <div class="flex min-w-0 flex-col">
                        <span class="font-medium">{{
                            order.buyerName ?? '—'
                        }}</span>
                        <span class="text-sm text-text-muted">
                            <span class="font-mono">{{ order.reference }}</span>
                            <span v-if="order.email"> · {{ order.email }}</span>
                            <span v-if="order.reversed" class="text-warning">
                                · {{ $t('Payment reversed') }}
                            </span>
                        </span>
                    </div>
                    <div class="flex flex-wrap items-center gap-2">
                        <span class="font-semibold">{{
                            formatMoney(order.totalGross, order.currency)
                        }}</span>
                        <Button
                            :disabled="busy !== null"
                            data-test="pay-cash"
                            @click="pay(order, 'cash')"
                        >
                            {{ $t('Cash') }}
                        </Button>
                        <Button
                            variant="outline"
                            :disabled="busy !== null"
                            data-test="pay-card"
                            @click="startCard(order)"
                        >
                            {{ $t('Card (SumUp)') }}
                        </Button>
                    </div>
                </div>
                <form
                    v-if="cardFor === order.id"
                    class="mt-3 flex flex-wrap items-end gap-2"
                    @submit.prevent="pay(order, 'card_terminal')"
                >
                    <div class="flex flex-col gap-1">
                        <label
                            :for="`ref-${order.id}`"
                            class="text-sm text-text-muted"
                        >
                            {{ $t('SumUp transaction number (optional)') }}
                        </label>
                        <Input
                            :id="`ref-${order.id}`"
                            v-model="reference"
                            maxlength="12"
                            data-test="card-reference"
                        />
                    </div>
                    <Button
                        type="submit"
                        :disabled="busy !== null || referenceInvalid"
                        data-test="confirm-card"
                    >
                        {{ $t('Book card payment') }}
                    </Button>
                    <p v-if="referenceInvalid" class="text-sm text-danger">
                        {{ $t('The number has 4 to 12 letters or digits.') }}
                    </p>
                </form>
                <p
                    v-if="errors[order.id]"
                    class="mt-2 text-sm text-danger"
                    role="alert"
                >
                    {{ errors[order.id] }}
                </p>
            </li>
        </ul>

        <p v-if="truncated" class="text-sm text-text-muted">
            {{ $t('More orders match. Narrow the search.') }}
        </p>

        <CancelUncollectedDialog
            v-if="canCancelUncollected"
            v-model:open="cancelOpen"
            :event-id="event.id"
        />
    </div>
</template>
