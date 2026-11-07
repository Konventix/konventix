<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import type { SortingState } from '@tanstack/vue-table';
import { trans } from 'laravel-vue-i18n';
import { computed, h } from 'vue';
import AdminPageHeader from '@/components/admin/AdminPageHeader.vue';
import { DataTable, col } from '@/components/admin/data-table';
import DataTableToolbar from '@/components/admin/DataTableToolbar.vue';
import type { BadgeVariants } from '@/components/ui/badge';
import { useConsoleSelection } from '@/composables/useConsoleSelection';
import { seedSelectionFilter, useDataTable } from '@/composables/useDataTable';
import type {
    DataTableFilterDef,
    DataTableFilters,
} from '@/composables/useDataTable';
import type { Paginated } from '@/composables/useDataTable';
import { formatEventDateTime } from '@/lib/datetime';
import { index as eventsIndex, show as showEvent } from '@/routes/admin/events';
import EventCreateDialog from '../../../components/admin/EventCreateDialog.vue';
import { eventStateLabel } from '../../../lib/labels';

type EventRow = Konventix.Event.Data.EventRowData;

const props = defineProps<{
    events: Paginated<EventRow>;
    brands: { id: string; name: string }[];
    filters: DataTableFilters & { brand: string | null };
}>();

const selection = useConsoleSelection();

// `seedSelectionFilter` carries a cleared filter forward as `all` — but only
// when the shell has a pick to have cleared.
const { filters, setSearch, setFilter, toggleSort, setPerPage, setPage } =
    useDataTable(() => eventsIndex().url, {
        ...props.filters,
        brand: seedSelectionFilter(
            props.filters.brand,
            selection.value?.brandId,
        ),
    });

/**
 * Brand only: this list is what the console's event selector points into, so
 * the event half of the selection deliberately does not apply. `clearValue:
 * 'all'` makes "All brands" survive the next visit.
 */
const filterDefs = computed<DataTableFilterDef[]>(() => [
    {
        name: 'brand',
        label: trans('Brands'),
        value: props.filters.brand,
        options: props.brands.map((brand) => ({
            value: brand.id,
            label: brand.name,
        })),
        clearValue: 'all',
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
    currentPage: props.events.current_page,
    lastPage: props.events.last_page,
    total: props.events.total,
    from: props.events.from,
    to: props.events.to,
}));

const stateVariants: Record<string, BadgeVariants['variant']> = {
    draft: 'outline',
    announced: 'secondary',
    published: 'secondary',
    running: 'secondary',
    concluded: 'outline',
    archived: 'outline',
    cancelled: 'destructive',
};

const columns = computed(() => [
    col.primary<EventRow>('name', {
        label: trans('Name'),
        href: (row) => showEvent(row.id),
        sortable: true,
        sub: (row) => row.slug,
    }),
    col.text<EventRow>('slug', {
        label: trans('Slug'),
        muted: true,
        sortable: true,
        priority: 'low',
    }),
    col.badge<EventRow>('state', {
        label: trans('State'),
        sortable: true,
        variant: (row) => stateVariants[row.state] ?? 'outline',
        text: (row) => eventStateLabel(row.state),
    }),
    // ADR-0027: the organizer's wall clock, sent as the instant it is in the
    // event's zone and worded on that clock; the zone is named only to a
    // reader whose own clock differs (ADR-0088).
    col.custom<EventRow>('startsAt', {
        label: trans('Starts'),
        sortable: true,
        sortKey: 'starts_at',
        cell: (row) =>
            h(
                'span',
                { class: 'text-text-muted' },
                formatEventDateTime(row.startsAt, row.timezone),
            ),
    }),
]);
</script>

<template>
    <Head :title="$t('Events')" />

    <div class="flex flex-col gap-6">
        <AdminPageHeader
            :title="$t('Events')"
            :description="$t('Every event across its lifecycle')"
        />

        <DataTableToolbar
            :search="filters.search ?? ''"
            :per-page="filters.per_page ?? 15"
            :filters="filterDefs"
            :search-placeholder="$t('Search events…')"
            @update:search="setSearch"
            @update:per-page="setPerPage"
            @update:filter="setFilter"
        >
            <template #actions>
                <EventCreateDialog :brands="props.brands" />
            </template>
        </DataTableToolbar>

        <DataTable
            data-test="events-table"
            :columns="columns"
            :data="props.events.data"
            :sorting="sorting"
            :pagination="pagination"
            :items-label="$t('events')"
            :empty="{ message: $t('No events yet.') }"
            :allowed-sorts="filters.sortable"
            @update:sorting="onSortingChange"
            @update:page="setPage"
        />
    </div>
</template>
