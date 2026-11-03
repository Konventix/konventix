<script setup lang="ts">
import { Head, router } from '@inertiajs/vue3';
import { Download } from '@lucide/vue';
import type { ColumnDef, SortingState } from '@tanstack/vue-table';
import { trans } from 'laravel-vue-i18n';
import { computed, ref } from 'vue';
import { toast } from 'vue-sonner';
import AdminPageHeader from '@/components/admin/AdminPageHeader.vue';
import { DataTable, col } from '@/components/admin/data-table';
import DataTableToolbar from '@/components/admin/DataTableToolbar.vue';
import { Button } from '@/components/ui/button';
import { useConsoleSelection } from '@/composables/useConsoleSelection';
import type {
    DataTableFilterDef,
    DataTableFilters,
} from '@/composables/useDataTable';
import { useDataTable } from '@/composables/useDataTable';
import {
    seedSelectionFilters,
    useSelectionListFilters,
} from '@/composables/useSelectionListFilters';
import type { RowAction } from '@/lib/rowActions';
import { document as invoiceDocument } from '@/routes/admin/invoices';
import {
    cancelUnpaid,
    index as ordersIndex,
    remind,
} from '@/routes/admin/orders';
import BookPaymentDialog from '../../../components/admin/BookPaymentDialog.vue';
import CancelOverdueDialog from '../../../components/admin/CancelOverdueDialog.vue';
import ExtendDeadlineDialog from '../../../components/admin/ExtendDeadlineDialog.vue';
import {
    awaitingSettlementColumns,
    orderColumns,
    reversalColumn,
} from './columns';
import type { OrderListRow, OrderRow } from './columns';
import { canBookPayment } from './reversals';

interface PaginatedOrders {
    data: OrderRow[];
    current_page: number;
    last_page: number;
    per_page: number;
    total: number;
    from: number | null;
    to: number | null;
}

const props = defineProps<{
    orders: PaginatedOrders;
    canDownloadDocuments: boolean;
    /** #359: reminder, extension and cancellation of unpaid orders. */
    canManageUnpaid: boolean;
    brands: { id: string; name: string }[];
    filters: DataTableFilters & {
        brand: string | null;
        view: string | null;
        provider: string | null;
        event: string | null;
    };
}>();

const selection = useConsoleSelection();

// `seedSelectionFilters` carries a cleared filter forward as `all` — but only
// when the shell has a pick to have cleared.
const {
    filters,
    setSearch,
    setFilter,
    toggleSort,
    setPerPage,
    setPage,
    navigate,
} = useDataTable(
    () => ordersIndex().url,
    seedSelectionFilters(props.filters, selection.value, false),
);

// D-SEL-01: the brand filter defaults to the console selection. Orders have no
// event select (the `event` filter arrives by link, from the event dashboard).
const { selectionDefs, chips, onFilterChange, onReset } =
    useSelectionListFilters({
        table: { filters, setFilter, navigate },
        selection,
        echoed: () => props.filters,
        brands: () => props.brands,
        events: null,
        labels: {
            brands: trans('Brands'),
            events: trans('Events'),
            allBrands: trans('All brands'),
            allEvents: trans('All events'),
        },
    });

const awaitingSettlement = computed(
    () => props.filters.view === 'awaiting-settlement',
);

const filterDefs = computed<DataTableFilterDef[]>(() => [
    ...selectionDefs.value,
    // ADR-0057 point 8: one view over the orders whose money is in
    // dispute — an open or final reversal, or a payment that arrived for
    // an order that could not take it (point 9, #6). A toolbar filter
    // rather than a tab strip, because that is what this list already is.
    {
        name: 'view',
        label: trans('Orders'),
        value: props.filters.view,
        options: [
            { value: 'reversals', label: trans('Reversals & unapplied money') },
            // #359: pending transfers and door payments, overdue first.
            {
                value: 'awaiting-settlement',
                label: trans('Awaiting settlement'),
            },
            // D-CHK-05: checkouts nobody paid for, which every other view
            // leaves out.
            { value: 'abandoned', label: trans('Abandoned checkouts') },
        ],
    },
    ...(awaitingSettlement.value
        ? [
              {
                  name: 'provider',
                  label: trans('Providers'),
                  value: props.filters.provider,
                  options: [
                      {
                          value: 'bank_transfer',
                          label: trans('Bank transfer (prepayment)'),
                      },
                      { value: 'on_site', label: trans('On site') },
                  ],
              },
          ]
        : []),
]);

/** Leaving the awaiting view drops its provider filter with it. */
function onListFilterChange(name: string, value: string | null): void {
    if (name === 'view' && value !== 'awaiting-settlement') {
        filters.provider = undefined;
    }

    onFilterChange(name, value);
}

/** The reversals view is a filter, so its empty state is its own sentence. */
const emptyMessage = computed(() =>
    awaitingSettlement.value
        ? trans('No order is waiting for a payment.')
        : props.filters.view === 'reversals'
          ? trans(
                'No reversals and no unapplied money — every payment sits where it belongs.',
            )
          : props.filters.view === 'abandoned'
            ? trans('No abandoned checkouts.')
            : trans(
                  'No orders yet — Commerce wakes up with the first paid registration.',
              ),
);

const sorting = computed<SortingState>(() =>
    filters.sort ? [{ id: filters.sort, desc: filters.dir === 'desc' }] : [],
);

function onSortingChange(next: SortingState): void {
    if (next.length > 0) {
        toggleSort(next[0].id);
    }
}

const pagination = computed(() => ({
    currentPage: props.orders.current_page,
    lastPage: props.orders.last_page,
    total: props.orders.total,
    from: props.orders.from,
    to: props.orders.to,
}));

const rows = computed<OrderListRow[]>(() =>
    props.orders.data.map((order) => ({
        ...order,
        number: order.invoice?.number ?? trans('Open order'),
    })),
);

/** The order the booking dialog is open for (#359). */
const bookingOrder = ref<OrderListRow | null>(null);
const bookingOpen = ref(false);

function openBooking(row: OrderListRow): void {
    bookingOrder.value = row;
    bookingOpen.value = true;
}

/** The order the deadline dialog is open for (#359). */
const extendingOrder = ref<OrderListRow | null>(null);
const extendOpen = ref(false);
const bulkCancelOpen = ref(false);

function openExtend(row: OrderListRow): void {
    extendingOrder.value = row;
    extendOpen.value = true;
}

/** A refusal (already reminded today, no address) arrives as a form error. */
function postRowAction(url: string): void {
    router.post(
        url,
        {},
        {
            preserveScroll: true,
            onError: (errors) => {
                toast.error(Object.values(errors)[0] ?? '');
            },
        },
    );
}

/**
 * The follow-up on an order that waits for a payment (#359). A door payment
 * has no payer to write to and no due day, so only a transfer is reminded or
 * extended; both kinds can be given up.
 */
function followUpActions(row: OrderListRow): RowAction[] {
    if (
        !awaitingSettlement.value ||
        !props.canManageUnpaid ||
        row.legacySource !== null ||
        row.status !== 'pending'
    ) {
        return [];
    }

    const transfer = row.pendingProvider === 'bank_transfer';

    return [
        ...(transfer
            ? [
                  {
                      label: trans('Send reminder'),
                      onSelect: () => postRowAction(remind(row.id).url),
                  },
                  {
                      label: trans('Extend deadline'),
                      onSelect: () => openExtend(row),
                  },
              ]
            : []),
        {
            label: trans('Cancel unpaid order'),
            destructive: true as const,
            onSelect: () => postRowAction(cancelUnpaid(row.id).url),
            confirm: {
                title: trans('Cancel this unpaid order?'),
                body: trans(
                    'Reserved coupon uses are given back, and where an invoice exists it will be credited. A confirmed registration stays and can be paid again with Pay now; one that is not yet confirmed is cancelled.',
                ),
                confirmLabel: trans('Cancel unpaid order'),
            },
        },
    ];
}

/**
 * Actions live here rather than in columns.ts because they need the page's
 * dialog state and route helpers.
 */
const columns = computed<ColumnDef<OrderListRow>[]>(() => [
    ...(awaitingSettlement.value
        ? awaitingSettlementColumns()
        : orderColumns()),
    // Only the reversals view renders it: on the ordinary list every cell
    // would be empty, and the status column already names a reversed order.
    ...(props.filters.view === 'reversals' ? [reversalColumn()] : []),
    col.actions<OrderListRow>(
        (row) => [
            ...(props.canDownloadDocuments &&
            row.invoice?.documentReady === true
                ? [
                      {
                          label: 'PDF',
                          icon: Download,
                          inline: true,
                          // A file download, not an Inertia visit.
                          onSelect: () => {
                              window.location.href = invoiceDocument(
                                  row.invoice?.id ?? '',
                              ).url;
                          },
                      },
                  ]
                : []),
            ...(row.legacySource === null && canBookPayment(row.status)
                ? [
                      {
                          label: trans('Book payment'),
                          inline: true,
                          onSelect: () => openBooking(row),
                      },
                  ]
                : []),
            ...followUpActions(row),
        ],
        {
            label: (row) =>
                trans('More actions for :name', { name: row.number }),
        },
    ),
]);
</script>

<template>
    <Head :title="$t('Orders')" />

    <div class="flex flex-col gap-6">
        <AdminPageHeader
            :title="$t('Orders')"
            :description="$t('Money owed and settled across registrations')"
        >
            <Button
                v-if="awaitingSettlement && canManageUnpaid"
                variant="outline"
                data-test="cancel-overdue"
                @click="bulkCancelOpen = true"
            >
                {{ $t('Cancel all overdue bank transfers') }}
            </Button>
        </AdminPageHeader>

        <p
            v-if="filters.event"
            class="flex flex-wrap items-center gap-2 text-sm text-text-muted"
            data-test="event-filter-notice"
        >
            {{ $t('Showing only the orders of one event.') }}
            <Button
                variant="link"
                size="sm"
                class="h-auto p-0"
                data-test="clear-event-filter"
                @click="setFilter('event', null)"
            >
                {{ $t('Show all events') }}
            </Button>
        </p>

        <DataTableToolbar
            :search="filters.search ?? ''"
            :per-page="filters.per_page ?? 15"
            :filters="filterDefs"
            :chips="chips"
            :search-placeholder="
                $t('Search by invoice number or registration…')
            "
            @update:search="setSearch"
            @update:per-page="setPerPage"
            @update:filter="onListFilterChange"
            @reset="onReset"
        />

        <DataTable
            data-test="orders-table"
            :columns="columns"
            :data="rows"
            :sorting="sorting"
            :pagination="pagination"
            :items-label="$t('orders')"
            :empty="{ message: emptyMessage }"
            :allowed-sorts="filters.sortable"
            @update:sorting="onSortingChange"
            @update:page="setPage"
        />

        <BookPaymentDialog
            v-model:open="bookingOpen"
            :order="bookingOrder"
            :label="bookingOrder?.invoice?.number ?? bookingOrder?.id"
        />

        <ExtendDeadlineDialog
            v-model:open="extendOpen"
            :order="extendingOrder"
            :label="extendingOrder?.reference"
        />

        <CancelOverdueDialog v-model:open="bulkCancelOpen" />
    </div>
</template>
