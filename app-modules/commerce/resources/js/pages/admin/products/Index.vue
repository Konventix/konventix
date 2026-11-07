<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import type { SortingState } from '@tanstack/vue-table';
import { trans } from 'laravel-vue-i18n';
import { computed } from 'vue';
import AdminPageHeader from '@/components/admin/AdminPageHeader.vue';
import { DataTable } from '@/components/admin/data-table';
import DataTableToolbar from '@/components/admin/DataTableToolbar.vue';
import { useConsoleSelection } from '@/composables/useConsoleSelection';
import type { DataTableFilters, Paginated } from '@/composables/useDataTable';
import { useDataTable } from '@/composables/useDataTable';
import {
    seedSelectionFilters,
    useSelectionListFilters,
} from '@/composables/useSelectionListFilters';
import { index as productsIndex } from '@/routes/admin/products';
import ProductCreateDialog from '../../../components/admin/ProductCreateDialog.vue';
import { productColumns } from './columns';
import type { ProductRow } from './columns';

const props = defineProps<{
    products: Paginated<ProductRow>;
    brands: { id: string; name: string }[];
    /** The brand filter's events, from the platform's event sources. */
    events: { id: string; name: string }[];
    filters: DataTableFilters & {
        brand: string | null;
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
    () => productsIndex().url,
    seedSelectionFilters(props.filters, selection.value, true),
);

// D-SEL-01: brand and event default to the console selection; products
// without an event stay listed under an event filter.
const {
    selectionDefs: filterDefs,
    chips,
    onFilterChange,
    onReset,
} = useSelectionListFilters({
    table: { filters, setFilter, navigate },
    selection,
    echoed: () => props.filters,
    brands: () => props.brands,
    events: () => props.events,
    labels: {
        brands: trans('Brands'),
        events: trans('Events'),
        allBrands: trans('All brands'),
        allEvents: trans('All events'),
    },
});

const sorting = computed<SortingState>(() =>
    filters.sort ? [{ id: filters.sort, desc: filters.dir === 'desc' }] : [],
);

function onSortingChange(next: SortingState): void {
    if (next.length > 0) {
        toggleSort(next[0].id);
    }
}

const pagination = computed(() => ({
    currentPage: props.products.current_page,
    lastPage: props.products.last_page,
    total: props.products.total,
    from: props.products.from,
    to: props.products.to,
}));

const columns = productColumns();
</script>

<template>
    <Head :title="$t('Products')" />

    <div class="flex flex-col gap-6">
        <AdminPageHeader
            :title="$t('Products')"
            :description="
                $t('A brand’s shop catalogue, with stock per variant')
            "
        />

        <DataTableToolbar
            :search="filters.search ?? ''"
            :per-page="filters.per_page ?? 15"
            :filters="filterDefs"
            :chips="chips"
            :search-placeholder="$t('Search name or slug…')"
            @update:search="setSearch"
            @update:per-page="setPerPage"
            @update:filter="onFilterChange"
            @reset="onReset"
        >
            <template #actions>
                <ProductCreateDialog
                    :can-create="Boolean(selection?.brandId)"
                />
            </template>
        </DataTableToolbar>

        <p
            v-if="!selection?.brandId"
            class="text-sm text-text-muted"
            role="status"
        >
            {{ $t('Pick a brand in the console shell to add a product.') }}
        </p>

        <DataTable
            data-test="products-table"
            :columns="columns"
            :data="products.data"
            :sorting="sorting"
            :row-count="products.total"
            :pagination="pagination"
            :get-row-id="(row: ProductRow) => row.id"
            :items-label="$t('products')"
            :empty="{ message: $t('No products found.') }"
            :allowed-sorts="filters.sortable"
            @update:sorting="onSortingChange"
            @update:page="setPage"
        />
    </div>
</template>
