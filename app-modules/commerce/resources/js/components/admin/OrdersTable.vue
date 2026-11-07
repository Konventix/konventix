<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import { Download } from '@lucide/vue';
import type { ColumnDef, SortingState } from '@tanstack/vue-table';
import { trans } from 'laravel-vue-i18n';
import { computed, ref } from 'vue';
import { toast } from 'vue-sonner';
import { DataTable, col } from '@/components/admin/data-table';
import type { Paginated } from '@/composables/useDataTable';
import type { RowAction } from '@/lib/rowActions';
import { document as invoiceDocument } from '@/routes/admin/invoices';
import { cancelUnpaid, remind } from '@/routes/admin/orders';
import {
    awaitingSettlementColumns,
    orderColumns,
    reversalColumn,
} from '../../pages/admin/orders/columns';
import type { OrderListRow, OrderRow } from '../../pages/admin/orders/columns';
import { canBookPayment } from '../../pages/admin/orders/reversals';
import BookPaymentDialog from './BookPaymentDialog.vue';
import ExtendDeadlineDialog from './ExtendDeadlineDialog.vue';

/**
 * The orders console's table: rows, the per-row actions (PDF, book a payment,
 * and the follow-up on an order awaiting settlement, #359) and the dialogs
 * those open. Filtering, sorting and paging stay with the page, which hears
 * `update:sorting` and `update:page`.
 */
const props = defineProps<{
    orders: Paginated<OrderRow>;
    /** The active `view` filter: it decides the columns and the row actions. */
    view: string | null;
    canDownloadDocuments: boolean;
    /** #359: reminder, extension and cancellation of unpaid orders. */
    canManageUnpaid: boolean;
    sorting: SortingState;
    allowedSorts?: string[];
    emptyMessage: string;
}>();

defineEmits<{
    'update:sorting': [next: SortingState];
    'update:page': [page: number];
}>();

const awaitingSettlement = computed(() => props.view === 'awaiting-settlement');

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
    ...(props.view === 'reversals' ? [reversalColumn()] : []),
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
    <DataTable
        data-test="orders-table"
        :columns="columns"
        :data="rows"
        :sorting="sorting"
        :pagination="pagination"
        :items-label="$t('orders')"
        :empty="{ message: emptyMessage }"
        :allowed-sorts="allowedSorts"
        @update:sorting="$emit('update:sorting', $event)"
        @update:page="$emit('update:page', $event)"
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
</template>
