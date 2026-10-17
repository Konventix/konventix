<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import type { ColumnDef, SortingState } from '@tanstack/vue-table';
import { trans } from 'laravel-vue-i18n';
import { computed, h } from 'vue';
import AdminPageHeader from '@/components/admin/AdminPageHeader.vue';
import { DataTable, col } from '@/components/admin/data-table';
import DataTableToolbar from '@/components/admin/DataTableToolbar.vue';
import { Badge } from '@/components/ui/badge';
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
    actorName: string | null;
    actorUsername: string | null;
    onBehalfOfName: string | null;
    subjectName: string | null;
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
    col.date<AuditRow>('occurredAt', {
        label: trans('When'),
        sortable: true,
        sortKey: 'occurred_at',
    }),
    col.custom<AuditRow>('action', {
        label: trans('Action'),
        sortable: true,
        cell: (entry) =>
            h('div', { class: 'flex flex-col' }, [
                h('span', { class: 'font-medium' }, entry.action),
                h(
                    'span',
                    { class: 'text-xs text-text-muted' },
                    summarizeContext(entry.context),
                ),
            ]),
    }),
    col.custom<AuditRow>('actor', {
        label: trans('Actor'),
        cell: (entry) => {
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
                        : h(Badge, { variant: 'outline' }, () => badge),
                    h(
                        'span',
                        { class: 'text-xs text-text-muted' },
                        entry.actorName
                            ? `${entry.actorName}${entry.actorUsername ? ` · @${entry.actorUsername}` : ''}`
                            : (entry.actorId ??
                                  entry.actorUserId ??
                                  trans('system')),
                    ),
                ]),
                entry.actorType === 'api_token' &&
                entry.onBehalfOfUserId !== null
                    ? h(
                          'span',
                          { class: 'text-xs text-text-muted' },
                          trans('on behalf of :user', {
                              user:
                                  entry.onBehalfOfName ??
                                  entry.onBehalfOfUserId,
                          }),
                      )
                    : null,
            ]);
        },
    }),
    col.custom<AuditRow>('subjectId', {
        label: trans('Data subject'),
        cell: (entry) =>
            h(
                'span',
                {
                    class: [
                        'text-sm text-text-muted',
                        entry.subjectName === null ? 'font-mono' : '',
                    ],
                },
                entry.subjectName ?? entry.subjectId ?? '—',
            ),
    }),
    col.text<AuditRow>('brandName', {
        label: trans('Brand'),
        muted: true,
        text: (entry) => entry.brandName ?? trans('operator'),
    }),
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
            :empty="{ message: $t('Nothing recorded yet.') }"
            :allowed-sorts="filters.sortable"
            @update:sorting="onSortingChange"
            @update:page="setPage"
        />
    </div>
</template>
