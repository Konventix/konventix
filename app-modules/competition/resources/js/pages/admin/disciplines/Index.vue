<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import type { ColumnDef, SortingState } from '@tanstack/vue-table';
import { trans } from 'laravel-vue-i18n';
import { computed } from 'vue';
import AdminPageHeader from '@/components/admin/AdminPageHeader.vue';
import { DataTable, col } from '@/components/admin/data-table';
import DataTableToolbar from '@/components/admin/DataTableToolbar.vue';
import type {
    DataTableFilterDef,
    DataTableFilters,
} from '@/composables/useDataTable';
import { useDataTable } from '@/composables/useDataTable';
import {
    edit as editDiscipline,
    index as disciplinesIndex,
} from '@/routes/admin/disciplines';
import DisciplineCreateDialog from '../../../components/admin/DisciplineCreateDialog.vue';
import { disciplineKindLabel } from '../../../components/public/labels';

/**
 * Disciplines (design §9): what is being contested and the defaults every
 * competition of it inherits — team size, the duration hint, draws
 * (ADR-0024, ADR-0062).
 *
 * The "Competitions" column says whether a discipline is still a free edit
 * or something people have already entered: team size freezes as soon as one
 * competition runs it, because that number decides which rosters count as
 * incomplete.
 *
 * Both "tabs" are toolbar filters declared once on the backend and once here
 * (.ai/rules/pages.md).
 */
type DisciplineRow = Konventix.Competition.Data.DisciplineRowData;

interface PaginatedDisciplines {
    data: DisciplineRow[];
    current_page: number;
    last_page: number;
    per_page: number;
    total: number;
    from: number | null;
    to: number | null;
}

const props = defineProps<{
    disciplines: PaginatedDisciplines;
    brands: { id: string; name: string }[];
    options: {
        kind: string[];
        linkedProvider: { value: string; label: string }[];
    };
    filters: DataTableFilters & { brand: string | null; kind: string | null };
}>();

const { filters, setSearch, setFilter, toggleSort, setPerPage, setPage } =
    useDataTable(() => disciplinesIndex().url, props.filters);

const filterDefs = computed<DataTableFilterDef[]>(() => [
    {
        name: 'brand',
        label: trans('Brands'),
        value: props.filters.brand,
        options: props.brands.map((brand) => ({
            value: brand.id,
            label: brand.name,
        })),
    },
    {
        name: 'kind',
        label: trans('Kinds'),
        value: props.filters.kind,
        options: props.options.kind.map((kind) => ({
            value: kind,
            label: disciplineKindLabel(kind),
        })),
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
    currentPage: props.disciplines.current_page,
    lastPage: props.disciplines.last_page,
    total: props.disciplines.total,
    from: props.disciplines.from,
    to: props.disciplines.to,
}));

const columns: ColumnDef<DisciplineRow>[] = [
    col.primary<DisciplineRow>('name', {
        label: trans('Name'),
        href: (row) => editDiscipline(row.id),
        sortable: true,
    }),
    col.badge<DisciplineRow>('kind', {
        label: trans('Kind'),
        variant: () => 'outline',
        text: (row) => disciplineKindLabel(row.kind),
    }),
    col.text<DisciplineRow>('brandName', {
        label: trans('Brand'),
        muted: true,
    }),
    col.number<DisciplineRow>('teamSize', {
        label: trans('Team size'),
        sortable: true,
        sortKey: 'team_size',
    }),
    col.number<DisciplineRow>('avgMatchMinutes', {
        label: trans('Ø match minutes'),
    }),
    col.text<DisciplineRow>('allowDraws', {
        label: trans('Draws'),
        text: (row) => (row.allowDraws ? trans('Yes') : trans('No')),
    }),
    col.number<DisciplineRow>('competitions', {
        label: trans('Competitions'),
    }),
];
</script>

<template>
    <Head :title="$t('Disciplines')" />

    <div class="flex flex-col gap-6">
        <AdminPageHeader
            :title="$t('Disciplines')"
            :description="
                $t(
                    'What is contested, and the defaults every competition of it inherits',
                )
            "
        />

        <DataTableToolbar
            :search="filters.search ?? ''"
            :per-page="filters.per_page ?? 15"
            :filters="filterDefs"
            :search-placeholder="$t('Search disciplines…')"
            @update:search="setSearch"
            @update:per-page="setPerPage"
            @update:filter="setFilter"
        >
            <template #actions>
                <DisciplineCreateDialog
                    :brands="props.brands"
                    :options="props.options"
                />
            </template>
        </DataTableToolbar>

        <DataTable
            data-test="disciplines-table"
            :columns="columns"
            :data="props.disciplines.data"
            :sorting="sorting"
            :pagination="pagination"
            :items-label="$t('disciplines')"
            :empty="{
                message: $t(
                    'No disciplines yet — create one per thing people compete at.',
                ),
            }"
            :allowed-sorts="filters.sortable"
            @update:sorting="onSortingChange"
            @update:page="setPage"
        />
    </div>
</template>
