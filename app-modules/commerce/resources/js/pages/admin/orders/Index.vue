<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import type { SortingState } from '@tanstack/vue-table';
import { trans } from 'laravel-vue-i18n';
import { computed, ref } from 'vue';
import AdminPageHeader from '@/components/admin/AdminPageHeader.vue';
import DataTableToolbar from '@/components/admin/DataTableToolbar.vue';
import { Button } from '@/components/ui/button';
import { useConsoleSelection } from '@/composables/useConsoleSelection';
import type {
    DataTableFilterDef,
    DataTableFilters,
    Paginated,
} from '@/composables/useDataTable';
import { useDataTable } from '@/composables/useDataTable';
import {
    seedSelectionFilters,
    useSelectionListFilters,
} from '@/composables/useSelectionListFilters';
import { index as ordersIndex } from '@/routes/admin/orders';
import CancelOverdueDialog from '../../../components/admin/CancelOverdueDialog.vue';
import OrdersTable from '../../../components/admin/OrdersTable.vue';
import type { OrderRow } from './columns';

const props = defineProps<{
    orders: Paginated<OrderRow>;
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

const bulkCancelOpen = ref(false);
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

        <OrdersTable
            :orders="props.orders"
            :view="props.filters.view"
            :can-download-documents="props.canDownloadDocuments"
            :can-manage-unpaid="props.canManageUnpaid"
            :sorting="sorting"
            :allowed-sorts="filters.sortable"
            :empty-message="emptyMessage"
            @update:sorting="onSortingChange"
            @update:page="setPage"
        />

        <CancelOverdueDialog v-model:open="bulkCancelOpen" />
    </div>
</template>
