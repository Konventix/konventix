<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import type { SortingState } from '@tanstack/vue-table';
import { trans } from 'laravel-vue-i18n';
import { computed } from 'vue';
import AdminPageHeader from '@/components/admin/AdminPageHeader.vue';
import { DataTable } from '@/components/admin/data-table';
import DataTableToolbar from '@/components/admin/DataTableToolbar.vue';
import { useConsoleSelection } from '@/composables/useConsoleSelection';
import type {
    DataTableFilterDef,
    DataTableFilters,
} from '@/composables/useDataTable';
import { seedSelectionFilter, useDataTable } from '@/composables/useDataTable';
import { index as suppressionsIndex } from '@/routes/admin/suppressions';
import { suppressionColumns } from './columns';
import type { SuppressionRow } from './columns';

/**
 * The Sperrliste (#562 §8.4): addresses a brand sends no more mail to, and
 * "Sperre aufheben". The state filter defaults to the live entries; "all"
 * is sent as `all` because absence means "active".
 */
interface PaginatedSuppressions {
    data: SuppressionRow[];
    current_page: number;
    last_page: number;
    per_page: number;
    total: number;
    from: number | null;
    to: number | null;
}

const props = defineProps<{
    suppressions: PaginatedSuppressions;
    brands: { id: string; name: string }[];
    filters: DataTableFilters & {
        brand: string | null;
        state: 'active' | 'lifted' | 'all';
    };
}>();

const selection = useConsoleSelection();

const { filters, setSearch, setFilter, toggleSort, setPerPage, setPage } =
    useDataTable(() => suppressionsIndex().url, {
        ...props.filters,
        brand: seedSelectionFilter(
            props.filters.brand,
            selection.value?.brandId,
        ),
    });

const filterDefs = computed<DataTableFilterDef[]>(() => [
    {
        name: 'brand',
        label: trans('Brand'),
        value: props.filters.brand,
        options: props.brands.map((brand) => ({
            value: brand.id,
            label: brand.name,
        })),
        clearValue: 'all',
    },
    {
        name: 'state',
        label: trans('Suppressions'),
        value: props.filters.state === 'all' ? null : props.filters.state,
        options: [
            { value: 'active', label: trans('Active') },
            { value: 'lifted', label: trans('Lifted') },
        ],
        clearValue: 'all',
    },
]);

const columns = suppressionColumns();

const sorting = computed<SortingState>(() =>
    filters.sort ? [{ id: filters.sort, desc: filters.dir === 'desc' }] : [],
);

function onSortingChange(next: SortingState): void {
    if (next.length > 0) {
        toggleSort(next[0].id);
    }
}

const pagination = computed(() => ({
    currentPage: props.suppressions.current_page,
    lastPage: props.suppressions.last_page,
    total: props.suppressions.total,
    from: props.suppressions.from,
    to: props.suppressions.to,
}));
</script>

<template>
    <Head :title="$t('Suppression list')" />

    <div class="flex flex-col gap-6">
        <AdminPageHeader
            :title="$t('Suppression list')"
            :description="
                $t(
                    'Addresses on this list get no more mail from the brand in question. Konventix puts addresses here when mail to them could not be delivered for good or repeatedly.',
                )
            "
        />

        <DataTableToolbar
            :search="filters.search ?? ''"
            :per-page="filters.per_page ?? 15"
            :filters="filterDefs"
            :search-placeholder="$t('Search address…')"
            @update:search="setSearch"
            @update:per-page="setPerPage"
            @update:filter="setFilter"
        />

        <DataTable
            data-test="suppressions-table"
            :columns="columns"
            :data="suppressions.data"
            :sorting="sorting"
            :row-count="suppressions.total"
            :pagination="pagination"
            :get-row-id="(row: SuppressionRow) => row.id"
            :items-label="$t('suppressions')"
            :empty="{ message: $t('No suppressed addresses.') }"
            :allowed-sorts="filters.sortable"
            @update:sorting="onSortingChange"
            @update:page="setPage"
        />
    </div>
</template>
