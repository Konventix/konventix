<script setup lang="ts" generic="TData">
import {
    ChevronDown,
    ChevronLeft,
    ChevronRight,
    ChevronsUpDown,
    ChevronUp,
} from '@lucide/vue';
import { FlexRender, getCoreRowModel, useVueTable } from '@tanstack/vue-table';
import type {
    Column,
    ColumnDef,
    SortingState,
    Updater,
} from '@tanstack/vue-table';
import { computed, onMounted } from 'vue';
import { Button } from '@/components/ui/button';
import {
    Table,
    TableBody,
    TableCell,
    TableEmpty,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import { assertColumns } from '@/lib/columnMeta';
import {
    sortingFromServer,
    sortingToServer,
    unsortableColumns,
} from '@/lib/sortableColumns';
import type { Href } from '@/lib/tableLink';

/**
 * Generic server-driven data table (ADR-0029 operator console), ported
 * concept from LanCore's per-page table markup + `useDataTable` composable.
 * Sorting, filtering and pagination are all manual — the parent page owns the
 * query params via `useDataTable` and re-requests the Inertia page.
 */
export interface DataTablePagination {
    currentPage: number;
    lastPage: number;
    total: number;
    from: number | null;
    to: number | null;
}

const props = withDefaults(
    defineProps<{
        columns: ColumnDef<TData, any>[];
        data: TData[];
        sorting?: SortingState;
        rowCount?: number;
        getRowId?: (row: TData) => string;
        empty?: { message: string; action?: { label: string; href: Href } };
        /** The sorts the controller allows (`filters.sortable`); dev-only warning for a column that is not one of them. */
        allowedSorts?: string[];
        /** @deprecated pass `empty`; removed in Task 29. */
        emptyMessage?: string;
        pagination?: DataTablePagination;
        itemsLabel?: string;
        /**
         * @deprecated D-TBL-01: no row click handlers; removed in Task 29.
         *
         * Shows a pointer cursor when the parent
         * listens for `rowClick`.
         *
         * The row click is a mouse convenience and never the only way in: a
         * `<tr>` cannot take focus, so a page that sets this must also render
         * a real link to the same destination in one of the row's cells, or
         * the destination is unreachable by keyboard (WCAG 2.1.1).
         */
        rowClickable?: boolean;
    }>(),
    {
        sorting: () => [],
        rowCount: undefined,
        getRowId: undefined,
        empty: undefined,
        allowedSorts: undefined,
        emptyMessage: undefined,
        pagination: undefined,
        itemsLabel: undefined,
        rowClickable: false,
    },
);

const emit = defineEmits<{
    (e: 'update:sorting', sorting: SortingState): void;
    (e: 'update:page', page: number): void;
    (e: 'rowClick', row: TData): void;
}>();

const table = useVueTable({
    get data() {
        return props.data;
    },
    columns: props.columns,
    getCoreRowModel: getCoreRowModel(),
    manualSorting: true,
    manualFiltering: true,
    manualPagination: true,
    rowCount: props.rowCount,
    getRowId: props.getRowId,
    state: {
        get sorting() {
            return sortingFromServer(props.columns, props.sorting ?? []);
        },
    },
    onSortingChange: (updater: Updater<SortingState>) => {
        const next =
            typeof updater === 'function'
                ? updater(sortingFromServer(props.columns, props.sorting ?? []))
                : updater;

        emit('update:sorting', sortingToServer(props.columns, next));
    },
});

onMounted(() => {
    if (import.meta.env.DEV) {
        assertColumns(props.columns);

        const bad = unsortableColumns(props.columns, props.allowedSorts);

        if (bad.length) {
            console.warn(
                `DataTable: sortable columns the server does not allow: ${bad.join(', ')}`,
            );
        }
    }
});

const hasPagination = computed(() => props.pagination !== undefined);

/**
 * `aria-sort` for a header cell. Only the sortable ones carry it at all —
 * on a column that cannot be sorted the attribute would claim an
 * unsorted-but-sortable column, which is a different statement.
 */
function ariaSort(
    column: Column<TData, unknown>,
): 'ascending' | 'descending' | 'none' | undefined {
    if (!column.getCanSort()) {
        return undefined;
    }

    return (
        {
            asc: 'ascending' as const,
            desc: 'descending' as const,
        }[column.getIsSorted() as 'asc' | 'desc'] ?? 'none'
    );
}
</script>

<template>
    <div class="flex flex-col">
        <Table
            :sticky-first="
                ['primary', 'select'].includes(columns[0]?.meta?.kind ?? '')
            "
        >
            <TableHeader>
                <tr
                    v-for="headerGroup in table.getHeaderGroups()"
                    :key="headerGroup.id"
                >
                    <TableHead
                        v-for="header in headerGroup.headers"
                        :key="header.id"
                        :align="header.column.columnDef.meta?.align"
                        :class="
                            header.column.columnDef.meta?.priority === 'low'
                                ? 'hidden md:table-cell'
                                : ''
                        "
                        :aria-sort="ariaSort(header.column)"
                    >
                        <template v-if="!header.isPlaceholder">
                            <!--
                                A sortable header is a button, not a clickable
                                cell: a `th` with a click handler cannot be
                                reached from the keyboard (WCAG 2.1.1).
                            -->
                            <button
                                v-if="header.column.getCanSort()"
                                type="button"
                                class="inline-flex cursor-pointer items-center gap-1 select-none hover:text-text"
                                @click="header.column.toggleSorting()"
                            >
                                <FlexRender
                                    :render="header.column.columnDef.header"
                                    :props="header.getContext()"
                                />
                                <ChevronUp
                                    v-if="header.column.getIsSorted() === 'asc'"
                                    class="size-3.5 text-text"
                                />
                                <ChevronDown
                                    v-else-if="
                                        header.column.getIsSorted() === 'desc'
                                    "
                                    class="size-3.5 text-text"
                                />
                                <ChevronsUpDown
                                    v-else
                                    class="size-3.5 opacity-40"
                                    aria-hidden="true"
                                />
                            </button>
                            <FlexRender
                                v-else
                                :render="header.column.columnDef.header"
                                :props="header.getContext()"
                            />
                        </template>
                    </TableHead>
                </tr>
            </TableHeader>
            <TableBody>
                <template v-if="table.getRowModel().rows.length">
                    <TableRow
                        v-for="row in table.getRowModel().rows"
                        :key="row.id"
                        :class="rowClickable ? 'cursor-pointer' : ''"
                        @click="
                            rowClickable
                                ? emit('rowClick', row.original)
                                : undefined
                        "
                    >
                        <TableCell
                            v-for="cell in row.getVisibleCells()"
                            :key="cell.id"
                            :align="cell.column.columnDef.meta?.align"
                            :class="
                                cell.column.columnDef.meta?.priority === 'low'
                                    ? 'hidden md:table-cell'
                                    : ''
                            "
                        >
                            <FlexRender
                                :render="cell.column.columnDef.cell"
                                :props="cell.getContext()"
                            />
                        </TableCell>
                    </TableRow>
                </template>
                <TableEmpty
                    v-else
                    :colspan="columns.length"
                    :message="
                        empty?.message ??
                        emptyMessage ??
                        $t('No results found.')
                    "
                    :action="empty?.action"
                />
            </TableBody>
        </Table>

        <div
            v-if="hasPagination && pagination"
            class="flex items-center justify-between border-t border-border px-1 py-3"
        >
            <span class="text-xs text-text-muted">
                <template v-if="pagination.from && pagination.to">
                    {{
                        $t('Showing :first–:last of :total :items', {
                            first: String(pagination.from),
                            last: String(pagination.to),
                            total: String(pagination.total),
                            items: itemsLabel ?? $t('results'),
                        })
                    }}
                </template>
                <template v-else>
                    {{
                        $t(':total :items', {
                            total: String(pagination.total),
                            items: itemsLabel ?? $t('results'),
                        })
                    }}
                </template>
            </span>
            <div class="flex items-center gap-1">
                <Button
                    variant="outline"
                    size="icon-sm"
                    :disabled="pagination.currentPage <= 1"
                    @click="emit('update:page', pagination.currentPage - 1)"
                >
                    <ChevronLeft class="size-4" />
                    <span class="sr-only">{{ $t('Previous page') }}</span>
                </Button>
                <span class="px-2 text-xs text-text-muted">
                    {{ pagination.currentPage }} / {{ pagination.lastPage }}
                </span>
                <Button
                    variant="outline"
                    size="icon-sm"
                    :disabled="pagination.currentPage >= pagination.lastPage"
                    @click="emit('update:page', pagination.currentPage + 1)"
                >
                    <ChevronRight class="size-4" />
                    <span class="sr-only">{{ $t('Next page') }}</span>
                </Button>
            </div>
        </div>
    </div>
</template>
