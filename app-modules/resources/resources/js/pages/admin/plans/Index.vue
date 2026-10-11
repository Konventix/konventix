<script setup lang="ts">
import { Head, router } from '@inertiajs/vue3';
import type { ColumnDef, SortingState } from '@tanstack/vue-table';
import { trans } from 'laravel-vue-i18n';
import { computed, h } from 'vue';
import AdminPageHeader from '@/components/admin/AdminPageHeader.vue';
import { DataTable, col } from '@/components/admin/data-table';
import DataTableToolbar from '@/components/admin/DataTableToolbar.vue';
import { Badge } from '@/components/ui/badge';
import { useConsoleSelection } from '@/composables/useConsoleSelection';
import type { DataTableFilters } from '@/composables/useDataTable';
import { useDataTable } from '@/composables/useDataTable';
import {
    seedSelectionFilters,
    useSelectionListFilters,
} from '@/composables/useSelectionListFilters';
import { formatDateTime } from '@/lib/datetime';
import {
    download as downloadPlan,
    edit as editPlan,
    index as plansIndex,
    publish as publishPlan,
    unpublish as unpublishPlan,
} from '@/routes/admin/plans';
import PlanCreateDialog from '../../../components/admin/PlanCreateDialog.vue';
import PlanImportDialog from '../../../components/admin/PlanImportDialog.vue';

/**
 * Hall plans of the operator's events (design §8.2): name, event, places,
 * version, published — with the create dialog, the import upload, the
 * export link and the publish toggle. The Edit link opens the plan editor
 * (§8.3); a plan can also be built by import.
 *
 * The export is a plain anchor, not an Inertia link: it is a file, and an
 * Inertia visit would fetch it over XHR and show the JSON in the error
 * modal.
 */
type PlanRow = Konventix.Resources.Data.PlanRowData;

interface PaginatedPlans {
    data: PlanRow[];
    current_page: number;
    last_page: number;
    per_page: number;
    total: number;
    from: number | null;
    to: number | null;
}

const props = defineProps<{
    plans: PaginatedPlans;
    brands: { id: string; name: string }[];
    events: {
        id: string;
        name: string;
        brandId: string;
        venues: Konventix.Resources.Data.PlanVenueOptionData[];
    }[];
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
    () => plansIndex().url,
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
    currentPage: props.plans.current_page,
    lastPage: props.plans.last_page,
    total: props.plans.total,
    from: props.plans.from,
    to: props.plans.to,
}));

function togglePublish(row: PlanRow): void {
    const route = row.publishedAt === null ? publishPlan : unpublishPlan;

    router.post(route(row.id).url, {}, { preserveScroll: true });
}

const columns: ColumnDef<PlanRow>[] = [
    col.primary<PlanRow>('name', {
        label: trans('Name'),
        href: (plan) => editPlan(plan.id),
        sortable: true,
        sub: (plan) => plan.floorLabel || null,
    }),
    col.text<PlanRow>('eventName', {
        label: trans('Event'),
        muted: true,
    }),
    col.number<PlanRow>('places', { label: trans('Places') }),
    col.number<PlanRow>('version', {
        label: trans('Version'),
        sortable: true,
    }),
    col.custom<PlanRow>('publishedAt', {
        label: trans('Published'),
        sortable: true,
        sortKey: 'published_at',
        cell: (plan) =>
            plan.publishedAt === null
                ? h(Badge, { variant: 'outline' }, () => trans('Draft'))
                : h(
                      'span',
                      { class: 'text-success' },
                      formatDateTime(plan.publishedAt),
                  ),
    }),
    col.actions<PlanRow>(
        (plan) => [
            {
                label:
                    plan.publishedAt === null
                        ? trans('Publish')
                        : trans('Unpublish'),
                inline: true,
                onSelect: () => togglePublish(plan),
            },
            {
                label: trans('Export'),
                inline: true,
                // A file download, not an Inertia visit: an XHR would show the
                // JSON in the error modal.
                onSelect: () => {
                    window.location.href = downloadPlan(plan.id).url;
                },
            },
        ],
        {
            label: (plan) =>
                trans('More actions for :name', { name: plan.name }),
        },
    ),
];
</script>

<template>
    <Head :title="$t('Seating plans')" />

    <div class="flex flex-col gap-6">
        <AdminPageHeader
            :title="$t('Seating plans')"
            :description="
                $t(
                    'Hall plans per event: draw or import, publish when the picker may show them',
                )
            "
        />

        <DataTableToolbar
            :search="filters.search ?? ''"
            :per-page="filters.per_page ?? 15"
            :filters="filterDefs"
            :chips="chips"
            :search-placeholder="$t('Search plans…')"
            @update:search="setSearch"
            @update:per-page="setPerPage"
            @update:filter="onFilterChange"
            @reset="onReset"
        >
            <template #actions>
                <PlanImportDialog
                    :brands="props.brands"
                    :events="props.events"
                />
                <PlanCreateDialog
                    :brands="props.brands"
                    :events="props.events"
                />
            </template>
        </DataTableToolbar>

        <DataTable
            data-test="plans-table"
            :columns="columns"
            :data="props.plans.data"
            :sorting="sorting"
            :pagination="pagination"
            :items-label="$t('plans')"
            :empty="{
                message: $t('No plans yet — create one or import a document.'),
            }"
            :allowed-sorts="filters.sortable"
            @update:sorting="onSortingChange"
            @update:page="setPage"
        />
    </div>
</template>
