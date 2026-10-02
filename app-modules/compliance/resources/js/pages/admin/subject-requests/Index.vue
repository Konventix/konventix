<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import type { ColumnDef, SortingState } from '@tanstack/vue-table';
import { trans, transChoice } from 'laravel-vue-i18n';
import { computed, h } from 'vue';
import AdminPageHeader from '@/components/admin/AdminPageHeader.vue';
import DataTable from '@/components/admin/DataTable.vue';
import DataTableToolbar from '@/components/admin/DataTableToolbar.vue';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { useConsoleSelection } from '@/composables/useConsoleSelection';
import type { DataTableFilters } from '@/composables/useDataTable';
import { useDataTable } from '@/composables/useDataTable';
import {
    seedSelectionFilters,
    useSelectionListFilters,
} from '@/composables/useSelectionListFilters';
import { formatCalendarDate } from '@/lib/datetime';
import {
    index as requestsIndex,
    show as showRequest,
} from '@/routes/admin/subject-requests';
import { requestStateLabel, requestTypeLabel } from '../../../lib/labels';

/**
 * The statutory queue. Sorted by deadline by default and showing days left
 * rather than a date, because the only question this screen answers is
 * "what runs out first".
 */
type RequestRow = {
    id: string;
    subjectId: string;
    brandName: string;
    type: Konventix.Compliance.Enums.DataSubjectRequestType;
    state: Konventix.Compliance.Enums.DataSubjectRequestState;
    deadlineAt: string;
    daysLeft: number;
    openModules: number;
};

interface PaginatedRequests {
    data: RequestRow[];
    current_page: number;
    last_page: number;
    per_page: number;
    total: number;
    from: number | null;
    to: number | null;
}

const props = defineProps<{
    requests: PaginatedRequests;
    states: Konventix.Compliance.Enums.DataSubjectRequestState[];
    types: Konventix.Compliance.Enums.DataSubjectRequestType[];
    brands: { id: string; name: string }[];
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
    () => requestsIndex().url,
    seedSelectionFilters(props.filters, selection.value, false),
);

// D-SEL-01: the brand filter defaults to the console selection.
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

/** 'all' is the absent filter — Select has no empty-value option. */
function setSelectFilter(key: 'state' | 'type', value: string): void {
    filters[key] = value === 'all' ? undefined : value;
    navigate({ page: undefined });
}

const pagination = computed(() => ({
    currentPage: props.requests.current_page,
    lastPage: props.requests.last_page,
    total: props.requests.total,
    from: props.requests.from,
    to: props.requests.to,
}));

const stateClasses: Record<
    Konventix.Compliance.Enums.DataSubjectRequestState,
    string
> = {
    received: 'bg-accent/15 text-accent',
    in_progress: 'bg-warning/15 text-warning',
    fulfilled: 'bg-success/15 text-success',
    refused: 'bg-subtle text-text-muted',
};

// A computed, not a constant: `trans()` must run after the catalog is loaded.
const columns = computed<ColumnDef<RequestRow>[]>(() => [
    {
        accessorKey: 'type',
        header: trans('Type'),
        enableSorting: true,
        cell: ({ row }) =>
            h('div', { class: 'flex flex-col' }, [
                h(
                    Link,
                    {
                        href: showRequest(row.original.id).url,
                        class: 'font-medium hover:text-accent',
                    },
                    () => requestTypeLabel(row.original.type),
                ),
                h(
                    'span',
                    { class: 'text-xs text-text-muted' },
                    row.original.subjectId,
                ),
            ]),
    },
    {
        accessorKey: 'state',
        header: trans('State'),
        enableSorting: true,
        cell: ({ row }) =>
            h(
                'span',
                {
                    class: `inline-flex rounded-full px-2 py-0.5 text-xs font-medium ${stateClasses[row.original.state]}`,
                },
                requestStateLabel(row.original.state),
            ),
    },
    {
        id: 'brand',
        header: trans('Brand'),
        cell: ({ row }) =>
            h('span', { class: 'text-text-muted' }, row.original.brandName),
    },
    {
        accessorKey: 'deadline_at',
        header: trans('Deadline'),
        enableSorting: true,
        cell: ({ row }) =>
            h('div', { class: 'flex flex-col' }, [
                h('span', {}, formatCalendarDate(row.original.deadlineAt)),
                h(
                    'span',
                    {
                        class:
                            row.original.daysLeft < 5
                                ? 'text-xs text-danger'
                                : 'text-xs text-text-muted',
                    },
                    row.original.daysLeft < 0
                        ? transChoice(
                              '{1} :count day overdue|[2,*] :count days overdue',
                              Math.abs(row.original.daysLeft),
                          )
                        : transChoice(
                              '{1} :count day left|[0,*] :count days left',
                              row.original.daysLeft,
                          ),
                ),
            ]),
    },
    {
        id: 'modules',
        header: trans('Modules open'),
        cell: ({ row }) =>
            h(
                'span',
                {
                    class:
                        row.original.openModules > 0
                            ? 'text-warning'
                            : 'text-text-muted',
                },
                String(row.original.openModules),
            ),
    },
]);
</script>

<template>
    <Head :title="$t('Data requests')" />

    <div class="flex flex-col gap-6">
        <AdminPageHeader
            :title="$t('Data requests')"
            :description="
                $t(
                    'Export, deletion and rectification requests, with their statutory deadlines',
                )
            "
        />

        <DataTableToolbar
            :search="filters.search ?? ''"
            :per-page="filters.per_page ?? 15"
            :search-placeholder="$t('Search subject id or email…')"
            @update:search="setSearch"
            :filters="selectionDefs"
            :chips="chips"
            @update:per-page="setPerPage"
            @update:filter="onFilterChange"
            @reset="onReset"
        >
            <template #actions>
                <Select
                    :model-value="(filters.state as string) ?? 'all'"
                    @update:model-value="
                        (value) => setSelectFilter('state', String(value))
                    "
                >
                    <SelectTrigger
                        class="w-40"
                        :aria-label="$t('Filter by state')"
                    >
                        <SelectValue />
                    </SelectTrigger>
                    <SelectContent>
                        <SelectItem value="all">{{
                            $t('All states')
                        }}</SelectItem>
                        <SelectItem
                            v-for="state in props.states"
                            :key="state"
                            :value="state"
                        >
                            {{ requestStateLabel(state) }}
                        </SelectItem>
                    </SelectContent>
                </Select>

                <Select
                    :model-value="(filters.type as string) ?? 'all'"
                    @update:model-value="
                        (value) => setSelectFilter('type', String(value))
                    "
                >
                    <SelectTrigger
                        class="w-36"
                        :aria-label="$t('Filter by request type')"
                    >
                        <SelectValue />
                    </SelectTrigger>
                    <SelectContent>
                        <SelectItem value="all">{{
                            $t('All request types')
                        }}</SelectItem>
                        <SelectItem
                            v-for="type in props.types"
                            :key="type"
                            :value="type"
                        >
                            {{ requestTypeLabel(type) }}
                        </SelectItem>
                    </SelectContent>
                </Select>
            </template>
        </DataTableToolbar>

        <DataTable
            data-test="subject-requests-table"
            :columns="columns"
            :data="props.requests.data"
            :sorting="sorting"
            :pagination="pagination"
            :items-label="$t('requests')"
            :empty-message="$t('No data requests.')"
            @update:sorting="onSortingChange"
            @update:page="setPage"
        />
    </div>
</template>
