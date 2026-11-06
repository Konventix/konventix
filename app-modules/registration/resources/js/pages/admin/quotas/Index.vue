<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import type { SortingState } from '@tanstack/vue-table';
import { trans } from 'laravel-vue-i18n';
import { computed, h, ref } from 'vue';
import AdminPageHeader from '@/components/admin/AdminPageHeader.vue';
import { DataTable, col } from '@/components/admin/data-table';
import DataTableToolbar from '@/components/admin/DataTableToolbar.vue';
import { useConsoleSelection } from '@/composables/useConsoleSelection';
import { useDataTable } from '@/composables/useDataTable';
import type { DataTableFilters } from '@/composables/useDataTable';
import type { Paginated } from '@/composables/useDataTable';
import {
    seedSelectionFilters,
    useSelectionListFilters,
} from '@/composables/useSelectionListFilters';
import { index as quotasIndex } from '@/routes/admin/quotas';
import QuotaCreateDialog from '../../../components/admin/QuotaCreateDialog.vue';
import QuotaEditDialog from '../../../components/admin/QuotaEditDialog.vue';
import type { CategoryOption } from '../../../lib/quotaCategories';

/**
 * Quotas are a standalone entity shared by several registration types
 * (ADR-0005), so they get their own screen and the list names the types
 * drawing on each one — "how many places are left" only means something
 * together with "for whom".
 *
 * `consumed` is never editable here: the registration Actions move it under a
 * row lock. Capacity is the lever an organizer has, and the server refuses to
 * cut it below what is already taken.
 *
 * `resourceTypeId` (design §12b, #282) links a quota to a Resources seat
 * category as its ceiling: blocking or reserving a place in that category
 * now consumes a unit here exactly as a sale would. `categoriesByBrand`
 * comes from Resources' `registration.quota-form.categories` slot — this
 * page never queries `resource_types` itself (ADR-0004).
 */
type QuotaRow = Konventix.Registration.Data.QuotaRowData;

const props = defineProps<{
    quotas: Paginated<QuotaRow>;
    brands: { id: string; name: string }[];
    categoriesByBrand: Record<string, CategoryOption[]>;
    filters: DataTableFilters & { brand: string | null };
}>();

const selection = useConsoleSelection();

const {
    filters,
    setSearch,
    setFilter,
    toggleSort,
    setPerPage,
    setPage,
    navigate,
} = useDataTable(
    () => quotasIndex().url,
    seedSelectionFilters(props.filters, selection.value, false),
);

// D-SEL-01: the brand filter defaults to the console selection. Quotas carry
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

const sorting = computed<SortingState>(() =>
    filters.sort ? [{ id: filters.sort, desc: filters.dir === 'desc' }] : [],
);

function onSortingChange(next: SortingState): void {
    if (next.length > 0) {
        toggleSort(next[0].id);
    }
}

const pagination = computed(() => ({
    currentPage: props.quotas.current_page,
    lastPage: props.quotas.last_page,
    total: props.quotas.total,
    from: props.quotas.from,
    to: props.quotas.to,
}));

const editing = ref<QuotaRow | null>(null);

function startEdit(quota: QuotaRow): void {
    editing.value = quota;
}

const columns = [
    // The edit surface is the dialog, not a page, so the name is a button
    // that reads as the table's links do (D-TBL-03) and opens it.
    col.custom<QuotaRow>('name', {
        label: trans('Name'),
        sortable: true,
        cell: (row) =>
            h('div', { class: 'flex flex-col' }, [
                h(
                    'button',
                    {
                        type: 'button',
                        class: 'self-start rounded-controls font-medium text-text underline decoration-border decoration-1 underline-offset-4 transition-colors hover:decoration-current focus-visible:outline-none focus-visible:ring-[3px] focus-visible:ring-ring/50',
                        onClick: () => startEdit(row),
                    },
                    row.name,
                ),
                h(
                    'span',
                    { class: 'text-xs text-text-muted' },
                    row.typeNames.length > 0
                        ? row.typeNames.join(', ')
                        : trans('No type draws on this quota'),
                ),
            ]),
    }),
    col.text<QuotaRow>('brandName', { label: trans('Brand'), muted: true }),
    col.text<QuotaRow>('categoryName', {
        label: trans('Category'),
        muted: true,
    }),
    col.number<QuotaRow>('capacity', {
        label: trans('Capacity'),
        sortable: true,
    }),
    col.number<QuotaRow>('consumed', {
        label: trans('Taken'),
        sortable: true,
    }),
    col.custom<QuotaRow>('remaining', {
        label: trans('Left'),
        align: 'right',
        cell: (row) =>
            h(
                'span',
                {
                    class: [
                        'font-medium tabular-nums',
                        row.remaining === 0 ? 'text-danger' : 'text-success',
                    ],
                },
                String(row.remaining),
            ),
    }),
];
</script>

<template>
    <Head :title="$t('Quotas')" />

    <div class="flex flex-col gap-6">
        <AdminPageHeader
            :title="$t('Quotas')"
            :description="
                $t('Shared capacity pools the registration types draw on')
            "
        />

        <DataTableToolbar
            :search="filters.search ?? ''"
            :per-page="filters.per_page ?? 15"
            :filters="selectionDefs"
            :chips="chips"
            :search-placeholder="$t('Search quotas…')"
            @update:search="setSearch"
            @update:per-page="setPerPage"
            @update:filter="onFilterChange"
            @reset="onReset"
        >
            <template #actions>
                <QuotaCreateDialog
                    :brands="props.brands"
                    :categories-by-brand="props.categoriesByBrand"
                />
            </template>
        </DataTableToolbar>

        <DataTable
            data-test="quotas-table"
            :columns="columns"
            :data="props.quotas.data"
            :sorting="sorting"
            :pagination="pagination"
            :items-label="$t('quotas')"
            :empty="{ message: $t('No quotas yet.') }"
            :allowed-sorts="filters.sortable"
            @update:sorting="onSortingChange"
            @update:page="setPage"
        />

        <QuotaEditDialog
            v-model:quota="editing"
            :categories-by-brand="props.categoriesByBrand"
        />
    </div>
</template>
