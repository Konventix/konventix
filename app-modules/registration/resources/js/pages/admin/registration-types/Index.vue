<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import type { SortingState } from '@tanstack/vue-table';
import { trans } from 'laravel-vue-i18n';
import { computed, h } from 'vue';
import AdminPageHeader from '@/components/admin/AdminPageHeader.vue';
import { DataTable, col } from '@/components/admin/data-table';
import DataTableToolbar from '@/components/admin/DataTableToolbar.vue';
import { Badge } from '@/components/ui/badge';
import { useConsoleSelection } from '@/composables/useConsoleSelection';
import { useDataTable } from '@/composables/useDataTable';
import type { DataTableFilters } from '@/composables/useDataTable';
import type { Paginated } from '@/composables/useDataTable';
import {
    seedSelectionFilters,
    useSelectionListFilters,
} from '@/composables/useSelectionListFilters';
import {
    edit as editType,
    index as typesIndex,
} from '@/routes/admin/registration-types';
import RegistrationTypeCreateDialog from '../../../components/admin/RegistrationTypeCreateDialog.vue';
import {
    approvalLabel,
    confirmationGateLabel,
    settlementLabel,
    visibilityLabel,
} from '../../../lib/labels';

/**
 * The offer, listed by its axes (ADR-0005): four independent settings that
 * turn one model into a visitor ticket, an exhibitor package, a speaker
 * invitation or a crew slot. The list shows all four, because a type's name
 * says nothing about how it behaves.
 *
 * Creation asks only for the identity of the type — event, name and the axes.
 * Grants, price and quotas are the editor's job on the next screen, where
 * there is room to explain what they mean.
 */
type TypeRow = Konventix.Registration.Data.RegistrationTypeRowData;

const props = defineProps<{
    types: Paginated<TypeRow>;
    brands: { id: string; name: string }[];
    events: { id: string; name: string; brandId: string }[];
    options: Record<string, string[]>;
    filters: DataTableFilters & { brand: string | null; event: string | null };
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
// options are the brand filter's events (all of them while it is cleared).
const { selectionDefs, chips, onFilterChange, onReset } =
    useSelectionListFilters({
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

const columns = [
    col.primary<TypeRow>('name', {
        label: trans('Name'),
        href: (row) => editType(row.id),
        sortable: true,
    }),
    col.link<TypeRow>('eventName', {
        label: trans('Offered on'),
        sortable: true,
        sortKey: 'event',
        href: (row) => row.eventPageUrl,
        external: true,
        text: (row) =>
            row.eventPageUrl === null
                ? row.eventName
                : trans(':event event page', { event: row.eventName }),
    }),
    col.custom<TypeRow>('axes', {
        label: trans('Axes'),
        cell: (row) =>
            h(
                'div',
                { class: 'flex flex-wrap gap-1' },
                [
                    visibilityLabel(row.visibility),
                    approvalLabel(row.approval),
                    settlementLabel(row.settlement),
                    confirmationGateLabel(row.confirmationGate),
                ].map((label) => h(Badge, { variant: 'outline' }, () => label)),
            ),
    }),
    col.money<TypeRow>('price', {
        label: trans('Net price'),
    }),
    col.custom<TypeRow>('registrations', {
        label: trans('Registrations'),
        align: 'right',
        cell: (row) =>
            h('div', { class: 'flex flex-col items-end' }, [
                h('span', { class: 'tabular-nums' }, String(row.registrations)),
                row.registrations > 0
                    ? h(
                          'span',
                          { class: 'text-xs text-warning' },
                          trans('terms frozen'),
                      )
                    : null,
            ]),
    }),
];
</script>

<template>
    <Head :title="$t('Registration types')" />

    <div class="flex flex-col gap-6">
        <AdminPageHeader
            :title="$t('Registration types')"
            :description="
                $t(
                    'The offer: visibility, approval, settlement and confirmation gate',
                )
            "
        />

        <p class="text-sm text-text-muted">
            {{
                $t(
                    'Types are offered on their event’s own public page, never in the shop, and only while their visibility is public.',
                )
            }}
        </p>

        <DataTableToolbar
            :search="filters.search ?? ''"
            :per-page="filters.per_page ?? 15"
            :filters="selectionDefs"
            :chips="chips"
            :search-placeholder="$t('Search types…')"
            @update:search="setSearch"
            @update:per-page="setPerPage"
            @update:filter="onFilterChange"
            @reset="onReset"
        >
            <template #actions>
                <RegistrationTypeCreateDialog
                    :brands="props.brands"
                    :events="props.events"
                    :options="props.options"
                />
            </template>
        </DataTableToolbar>

        <DataTable
            data-test="registration-types-table"
            :columns="columns"
            :data="props.types.data"
            :sorting="sorting"
            :pagination="pagination"
            :items-label="$t('types')"
            :empty="{ message: $t('No registration types yet.') }"
            :allowed-sorts="filters.sortable"
            @update:sorting="onSortingChange"
            @update:page="setPage"
        />
    </div>
</template>
