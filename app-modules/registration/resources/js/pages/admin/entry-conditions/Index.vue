<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import type { SortingState } from '@tanstack/vue-table';
import { trans } from 'laravel-vue-i18n';
import { computed, h } from 'vue';
import AdminPageHeader from '@/components/admin/AdminPageHeader.vue';
import { DataTable, col } from '@/components/admin/data-table';
import DataTableToolbar from '@/components/admin/DataTableToolbar.vue';
import { useConsoleSelection } from '@/composables/useConsoleSelection';
import { useDataTable } from '@/composables/useDataTable';
import type {
    DataTableFilterDef,
    DataTableFilters,
} from '@/composables/useDataTable';
import type { Paginated } from '@/composables/useDataTable';
import {
    seedSelectionFilters,
    useSelectionListFilters,
} from '@/composables/useSelectionListFilters';
import {
    edit as editCondition,
    index as conditionsIndex,
} from '@/routes/admin/entry-conditions';
import EntryConditionCreateDialog from '../../../components/admin/EntryConditionCreateDialog.vue';
import { verificationLabel } from '../../../lib/labels';

/**
 * What a reduced fare rests on (ADR-0066 §9.1): the catalogue of conditions
 * a brand may hang on its registration types.
 *
 * Creation asks for the identity of the condition — brand, key, name and the
 * sentence. Everything that needs explaining (the document hint, how it is
 * verified, the live preview of the checkbox) is the editor's job on the
 * next screen, the same split the registration types make.
 *
 * There is no delete. A condition is archived, and archived rows are hidden
 * unless asked for: every declaration that ever named one stays readable.
 */
type ConditionRow = Konventix.Registration.Data.EntryConditionRowData;

const props = defineProps<{
    conditions: Paginated<ConditionRow>;
    brands: { id: string; name: string }[];
    /** The brand filter's events, from Registration's own read model. */
    events: { id: string; name: string }[];
    options: Record<string, string[]>;
    filters: DataTableFilters & {
        brand: string | null;
        event: string | null;
        archived: string | null;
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
    () => conditionsIndex().url,
    seedSelectionFilters(props.filters, selection.value, true),
);

// D-SEL-01: brand and event default to the console selection. A condition
// without an event applies to all of its brand's events, so it stays listed
// under an event filter.
const { selectionDefs, chips, onFilterChange, onReset } =
    useSelectionListFilters({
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

const filterDefs = computed<DataTableFilterDef[]>(() => [
    ...selectionDefs.value,
    {
        name: 'archived',
        label: trans('Archived'),
        value: props.filters.archived,
        options: [{ value: 'yes', label: trans('Show archived') }],
    },
]);

const sorting = computed<SortingState>(() =>
    filters.sort ? [{ id: filters.sort, desc: filters.dir === 'desc' }] : [],
);

function onSortingChange(next: SortingState): void {
    if (next.length > 0) {
        toggleSort(next[0].id);
    }
}

const pagination = computed(() => ({
    currentPage: props.conditions.current_page,
    lastPage: props.conditions.last_page,
    total: props.conditions.total,
    from: props.conditions.from,
    to: props.conditions.to,
}));

const columns = [
    col.primary<ConditionRow>('name', {
        label: trans('Name'),
        href: (row) => editCondition(row.id),
        sortable: true,
        sub: (row) => row.brandName,
    }),
    col.text<ConditionRow>('key', {
        label: trans('Key'),
        sortable: true,
        mono: true,
    }),
    col.text<ConditionRow>('assertionText', {
        label: trans('What the registrant confirms'),
        muted: true,
    }),
    col.badge<ConditionRow>('verification', {
        label: trans('Verification'),
        sortable: true,
        variant: () => 'outline',
        text: (row) => verificationLabel(row.verification),
    }),
    col.custom<ConditionRow>('types', {
        label: trans('On types'),
        align: 'right',
        cell: (row) =>
            h('div', { class: 'flex flex-col items-end' }, [
                h('span', { class: 'tabular-nums' }, String(row.types)),
                row.archived
                    ? h(
                          'span',
                          { class: 'text-xs text-warning' },
                          trans('archived'),
                      )
                    : null,
            ]),
    }),
];
</script>

<template>
    <Head :title="$t('Entry conditions')" />

    <div class="flex flex-col gap-6">
        <AdminPageHeader
            :title="$t('Entry conditions')"
            :description="
                $t(
                    'What a reduced fare rests on: the sentence a registrant confirms, and the document the door asks for',
                )
            "
        />

        <p class="text-sm text-text-muted">
            {{
                $t(
                    'A condition is written once per brand and reused on as many registration types as you like. It is archived, never deleted — every declaration that ever named it stays readable.',
                )
            }}
        </p>

        <DataTableToolbar
            :search="filters.search ?? ''"
            :per-page="filters.per_page ?? 15"
            :filters="filterDefs"
            :chips="chips"
            :search-placeholder="$t('Search name or key…')"
            @update:search="setSearch"
            @update:per-page="setPerPage"
            @update:filter="onFilterChange"
            @reset="onReset"
        >
            <template #actions>
                <EntryConditionCreateDialog
                    :brands="props.brands"
                    :options="props.options"
                />
            </template>
        </DataTableToolbar>

        <DataTable
            data-test="entry-conditions-table"
            :columns="columns"
            :data="props.conditions.data"
            :sorting="sorting"
            :pagination="pagination"
            :items-label="$t('entry conditions')"
            :empty="{ message: $t('No entry conditions yet.') }"
            :allowed-sorts="filters.sortable"
            @update:sorting="onSortingChange"
            @update:page="setPage"
        />
    </div>
</template>
