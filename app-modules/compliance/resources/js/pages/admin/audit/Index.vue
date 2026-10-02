<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import type { ColumnDef, SortingState } from '@tanstack/vue-table';
import { trans } from 'laravel-vue-i18n';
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
import { formatDateTime } from '@/lib/datetime';
import { index as auditIndex } from '@/routes/admin/audit';

/**
 * One page over one table, filtered — LanCore had ten per-entity `Audit.vue`
 * screens. The trail is a single record of privileged action, not a feature
 * each model grows its own copy of.
 *
 * Read-only: there is no write endpoint to call.
 */
type AuditRow = {
    id: string;
    action: string;
    actorUserId: string | null;
    actorType: 'user' | 'api_token' | 'system';
    actorId: string | null;
    onBehalfOfUserId: string | null;
    subjectId: string | null;
    brandName: string | null;
    context: Record<string, unknown>;
    occurredAt: string;
};

interface PaginatedEntries {
    data: AuditRow[];
    current_page: number;
    last_page: number;
    per_page: number;
    total: number;
    from: number | null;
    to: number | null;
}

const props = defineProps<{
    entries: PaginatedEntries;
    actions: string[];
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
    () => auditIndex().url,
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
function setActionFilter(value: string): void {
    filters.action = value === 'all' ? undefined : value;
    navigate({ page: undefined });
}

const pagination = computed(() => ({
    currentPage: props.entries.current_page,
    lastPage: props.entries.last_page,
    total: props.entries.total,
    from: props.entries.from,
    to: props.entries.to,
}));

function summarizeContext(context: Record<string, unknown>): string {
    return Object.entries(context)
        .filter(([, value]) => value !== null && value !== '')
        .map(([key, value]) => `${key}: ${String(value)}`)
        .join(' · ');
}

// A computed, not a constant: `trans()` must run after the catalog is loaded.
const columns = computed<ColumnDef<AuditRow>[]>(() => [
    {
        accessorKey: 'occurred_at',
        header: trans('When'),
        enableSorting: true,
        cell: ({ row }) =>
            h(
                'span',
                { class: 'whitespace-nowrap' },
                formatDateTime(row.original.occurredAt),
            ),
    },
    {
        accessorKey: 'action',
        header: trans('Action'),
        enableSorting: true,
        cell: ({ row }) =>
            h('div', { class: 'flex flex-col' }, [
                h('span', { class: 'font-medium' }, row.original.action),
                h(
                    'span',
                    { class: 'text-xs text-text-muted' },
                    summarizeContext(row.original.context),
                ),
            ]),
    },
    {
        id: 'actor',
        header: trans('Actor'),
        cell: ({ row }) => {
            const entry = row.original;
            const badge =
                entry.actorType === 'api_token'
                    ? trans('API token')
                    : entry.actorType === 'system'
                      ? trans('System')
                      : null;

            return h('div', { class: 'flex flex-col gap-0.5' }, [
                h('span', { class: 'flex items-center gap-1.5' }, [
                    badge === null
                        ? null
                        : h(
                              'span',
                              {
                                  class: 'rounded border border-border px-1.5 py-0.5 text-[10px] font-medium uppercase',
                              },
                              badge,
                          ),
                    h(
                        'span',
                        { class: 'text-xs text-text-muted' },
                        entry.actorId ?? entry.actorUserId ?? trans('system'),
                    ),
                ]),
                entry.actorType === 'api_token' &&
                entry.onBehalfOfUserId !== null
                    ? h(
                          'span',
                          { class: 'text-xs text-text-muted' },
                          trans('on behalf of :user', {
                              user: entry.onBehalfOfUserId,
                          }),
                      )
                    : null,
            ]);
        },
    },
    {
        id: 'subject',
        header: trans('Data subject'),
        cell: ({ row }) =>
            h(
                'span',
                { class: 'text-xs text-text-muted' },
                row.original.subjectId ?? '—',
            ),
    },
    {
        id: 'brand',
        header: trans('Brand'),
        cell: ({ row }) =>
            h(
                'span',
                { class: 'text-text-muted' },
                row.original.brandName ?? trans('operator'),
            ),
    },
]);
</script>

<template>
    <Head :title="$t('Audit trail')" />

    <div class="flex flex-col gap-6">
        <AdminPageHeader
            :title="$t('Audit trail')"
            :description="
                $t(
                    'Privileged actions across every brand — appended, never edited',
                )
            "
        />

        <DataTableToolbar
            :search="filters.search ?? ''"
            :per-page="filters.per_page ?? 15"
            :search-placeholder="$t('Search action, actor or subject…')"
            @update:search="setSearch"
            :filters="selectionDefs"
            :chips="chips"
            @update:per-page="setPerPage"
            @update:filter="onFilterChange"
            @reset="onReset"
        >
            <template #actions>
                <Select
                    :model-value="(filters.action as string) ?? 'all'"
                    @update:model-value="
                        (value) => setActionFilter(String(value))
                    "
                >
                    <SelectTrigger
                        class="w-64"
                        :aria-label="$t('Filter by action')"
                    >
                        <SelectValue />
                    </SelectTrigger>
                    <SelectContent>
                        <SelectItem value="all">{{
                            $t('All actions')
                        }}</SelectItem>
                        <SelectItem
                            v-for="action in props.actions"
                            :key="action"
                            :value="action"
                        >
                            {{ action }}
                        </SelectItem>
                    </SelectContent>
                </Select>
            </template>
        </DataTableToolbar>

        <DataTable
            data-test="audit-table"
            :columns="columns"
            :data="props.entries.data"
            :sorting="sorting"
            :pagination="pagination"
            :items-label="$t('entries')"
            :empty-message="$t('Nothing recorded yet.')"
            @update:sorting="onSortingChange"
            @update:page="setPage"
        />
    </div>
</template>
