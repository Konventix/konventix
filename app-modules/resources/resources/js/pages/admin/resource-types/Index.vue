<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import type { ColumnDef, SortingState } from '@tanstack/vue-table';
import { trans } from 'laravel-vue-i18n';
import { computed, h } from 'vue';
import AdminPageHeader from '@/components/admin/AdminPageHeader.vue';
import { DataTable, col } from '@/components/admin/data-table';
import DataTableToolbar from '@/components/admin/DataTableToolbar.vue';
import { useConsoleSelection } from '@/composables/useConsoleSelection';
import type { DataTableFilters } from '@/composables/useDataTable';
import { useDataTable } from '@/composables/useDataTable';
import {
    seedSelectionFilters,
    useSelectionListFilters,
} from '@/composables/useSelectionListFilters';
import {
    edit as editType,
    index as typesIndex,
} from '@/routes/admin/resource-types';
import ResourceTypeCreateDialog from '../../../components/admin/ResourceTypeCreateDialog.vue';
import { capacityModeLabel } from '../../../components/plan/labels';

/**
 * Categories of an event (design §8.1): what a place is, what a seating
 * grant may choose from, and how the picker draws it — a colour token and a
 * symbol, because state is never conveyed by colour alone (BFSG).
 *
 * The "Bookable places" column is deliberately not a raw row count
 * (`ResourceTypeRowData`, #282): it is what the operator reads off this
 * screen to size the category's Registration quota capacity, so it counts
 * only published, unblocked places.
 *
 * The event filter is a toolbar filter declared once on the backend and
 * once here (.ai/rules/pages.md); the options are this module's own event
 * projection (ADR-0004).
 */
type TypeRow = Konventix.Resources.Data.ResourceTypeRowData;

interface PaginatedTypes {
    data: TypeRow[];
    current_page: number;
    last_page: number;
    per_page: number;
    total: number;
    from: number | null;
    to: number | null;
}

const props = defineProps<{
    types: PaginatedTypes;
    brands: { id: string; name: string }[];
    events: { id: string; name: string; brandId: string }[];
    options: { mode: string[]; token: string[] };
    filters: DataTableFilters & {
        brand: string | null;
        event: string | null;
    };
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
    () => typesIndex().url,
    seedSelectionFilters(props.filters, selection.value, true),
);

// D-SEL-01: brand and event default to the console selection. The event
// options are the brand filter's events; the create dialogs keep all of them.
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
    events: () =>
        props.events.filter(
            (event) =>
                props.filters.brand === null ||
                event.brandId === props.filters.brand,
        ),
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
    currentPage: props.types.current_page,
    lastPage: props.types.last_page,
    total: props.types.total,
    from: props.types.from,
    to: props.types.to,
}));

const columns: ColumnDef<TypeRow>[] = [
    col.primary<TypeRow>('name', {
        label: trans('Name'),
        href: (type) => editType(type.id),
        sortable: true,
    }),
    col.text<TypeRow>('eventName', {
        label: trans('Event'),
        muted: true,
    }),
    col.custom<TypeRow>('token', {
        label: trans('Token'),
        cell: (type) =>
            h('span', { class: 'inline-flex items-center gap-2' }, [
                h('span', {
                    class: 'size-3 rounded-full border border-border',
                    style: { backgroundColor: `var(--${type.token})` },
                    'aria-hidden': 'true',
                }),
                h('span', { class: 'text-text-muted' }, type.token),
            ]),
    }),
    col.text<TypeRow>('symbol', {
        label: trans('Symbol'),
        muted: true,
        text: (type) => type.symbol ?? '—',
    }),
    col.number<TypeRow>('sortOrder', {
        label: trans('Sort order'),
        sortable: true,
        sortKey: 'sort_order',
    }),
    col.badge<TypeRow>('mode', {
        label: trans('Mode'),
        variant: () => 'outline',
        text: (type) => capacityModeLabel(type.mode),
    }),
    // Bookable, not raw — see the module docblock above.
    col.number<TypeRow>('places', { label: trans('Bookable places') }),
];
</script>

<template>
    <Head :title="$t('Categories')" />

    <div class="flex flex-col gap-6">
        <AdminPageHeader
            :title="$t('Categories')"
            :description="
                $t(
                    'What a place is: the categories a seating grant chooses from and the picker draws',
                )
            "
        />

        <DataTableToolbar
            :search="filters.search ?? ''"
            :per-page="filters.per_page ?? 15"
            :filters="filterDefs"
            :chips="chips"
            :search-placeholder="$t('Search categories…')"
            @update:search="setSearch"
            @update:per-page="setPerPage"
            @update:filter="onFilterChange"
            @reset="onReset"
        >
            <template #actions>
                <ResourceTypeCreateDialog
                    :brands="props.brands"
                    :events="props.events"
                    :options="props.options"
                />
            </template>
        </DataTableToolbar>

        <DataTable
            data-test="resource-types-table"
            :columns="columns"
            :data="props.types.data"
            :sorting="sorting"
            :pagination="pagination"
            :items-label="$t('categories')"
            :empty="{
                message: $t(
                    'No categories yet — create one per kind of place.',
                ),
            }"
            :allowed-sorts="filters.sortable"
            @update:sorting="onSortingChange"
            @update:page="setPage"
        />
    </div>
</template>
