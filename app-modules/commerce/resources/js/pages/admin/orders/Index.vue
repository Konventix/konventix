<script setup lang="ts">
import { Head, router } from '@inertiajs/vue3';
import { Download } from '@lucide/vue';
import type { ColumnDef, SortingState } from '@tanstack/vue-table';
import { trans } from 'laravel-vue-i18n';
import { computed, ref } from 'vue';
import { h } from 'vue';
import AdminPageHeader from '@/components/admin/AdminPageHeader.vue';
import DataTable from '@/components/admin/DataTable.vue';
import DataTableToolbar from '@/components/admin/DataTableToolbar.vue';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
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
import { document as invoiceDocument } from '@/routes/admin/invoices';
import {
    bookPayment,
    index as ordersIndex,
    show as showOrder,
} from '@/routes/admin/orders';
import { orderColumns, reversalColumn } from './columns';
import type { OrderRow } from './columns';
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
    brands: { id: string; name: string }[];
    filters: DataTableFilters & { brand: string | null; view: string | null };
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

// D-SEL-01: the brand filter defaults to the console selection. Orders carry
// no event, so there is no event filter.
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
        ],
    },
]);

/** The reversals view is a filter, so its empty state is its own sentence. */
const emptyMessage = computed(() =>
    props.filters.view === 'reversals'
        ? trans(
              'No reversals and no unapplied money — every payment sits where it belongs.',
          )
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

/** The order awaiting "really book this payment?" confirmation. */
const bookingOrder = ref<OrderRow | null>(null);
const booking = ref(false);

function confirmBooking(): void {
    if (bookingOrder.value === null) {
        return;
    }

    booking.value = true;
    router.post(
        bookPayment(bookingOrder.value.id).url,
        {},
        {
            preserveScroll: true,
            onFinish: () => {
                booking.value = false;
                bookingOrder.value = null;
            },
        },
    );
}

/**
 * Actions live here rather than in columns.ts because they need the page's
 * dialog state and route helpers.
 */
const columns = computed<ColumnDef<OrderRow>[]>(() => [
    ...orderColumns(),
    // Only the reversals view renders it: on the ordinary list every cell
    // would be empty, and the status column already names a reversed order.
    ...(props.filters.view === 'reversals' ? [reversalColumn()] : []),
    {
        id: 'actions',
        header: '',
        enableSorting: false,
        cell: ({ row }) => {
            const cells = [];

            if (row.original.invoice?.documentReady) {
                cells.push(
                    h(
                        'a',
                        {
                            href: invoiceDocument(row.original.invoice.id).url,
                            class: 'inline-flex items-center gap-1 text-sm text-text-muted hover:text-text',
                        },
                        [h(Download, { class: 'size-4' }), 'PDF'],
                    ),
                );
            }

            if (
                row.original.legacySource === null &&
                canBookPayment(row.original.status)
            ) {
                cells.push(
                    h(
                        Button,
                        {
                            variant: 'secondary',
                            size: 'sm',
                            onClick: () => (bookingOrder.value = row.original),
                        },
                        () => trans('Book payment'),
                    ),
                );
            }

            return h(
                'div',
                { class: 'flex items-center justify-end gap-3' },
                cells,
            );
        },
    },
]);
</script>

<template>
    <Head :title="$t('Orders')" />

    <div class="flex flex-col gap-6">
        <AdminPageHeader
            :title="$t('Orders')"
            :description="$t('Money owed and settled across registrations')"
        />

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
            @update:filter="onFilterChange"
            @reset="onReset"
        />

        <DataTable
            data-test="orders-table"
            :columns="columns"
            :data="props.orders.data"
            :sorting="sorting"
            :pagination="pagination"
            :items-label="$t('orders')"
            :empty-message="emptyMessage"
            row-clickable
            @row-click="(row: OrderRow) => router.visit(showOrder(row.id))"
            @update:sorting="onSortingChange"
            @update:page="setPage"
        />

        <Dialog
            :open="bookingOrder !== null"
            @update:open="(value) => !value && (bookingOrder = null)"
        >
            <DialogContent>
                <DialogHeader>
                    <DialogTitle>{{ $t('Book manual payment') }}</DialogTitle>
                    <DialogDescription>
                        {{ $t('Mark as paid by bank transfer:') }}
                        <span class="font-medium">{{
                            bookingOrder?.invoice?.number ?? bookingOrder?.id
                        }}</span>
                        ({{ bookingOrder?.totalGross }}
                        {{ bookingOrder?.currency }}).
                        {{
                            $t(
                                'Registration will be notified and an on-payment confirmation completes immediately.',
                            )
                        }}
                    </DialogDescription>
                </DialogHeader>
                <DialogFooter>
                    <Button
                        variant="secondary"
                        :disabled="booking"
                        @click="bookingOrder = null"
                    >
                        {{ $t('Cancel') }}
                    </Button>
                    <Button :disabled="booking" @click="confirmBooking">
                        {{ $t('Book payment') }}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    </div>
</template>
