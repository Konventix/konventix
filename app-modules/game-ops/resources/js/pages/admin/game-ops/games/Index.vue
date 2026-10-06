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
    edit as editGame,
    index as gamesIndex,
} from '@/routes/admin/game-ops/games';
import GameCreateDialog from '../../../../components/admin/GameCreateDialog.vue';

/**
 * A brand's game catalogue (design §11 "Games"). Competition's discipline
 * editor offers these games and their modes once they are saved here
 * (`GameCatalogued`, ADR-0062). A retired game stays listed and stops being
 * offered.
 */
type GameRow = Konventix.GameOps.Data.GameRowData;

interface PaginatedGames {
    data: GameRow[];
    current_page: number;
    last_page: number;
    per_page: number;
    total: number;
    from: number | null;
    to: number | null;
}

const props = defineProps<{
    games: PaginatedGames;
    brands: { id: string; name: string }[];
    engines: string[];
    filters: DataTableFilters & { brand: string | null };
}>();

const { filters, setSearch, setFilter, toggleSort, setPerPage, setPage } =
    useDataTable(() => gamesIndex().url, props.filters);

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
    currentPage: props.games.current_page,
    lastPage: props.games.last_page,
    total: props.games.total,
    from: props.games.from,
    to: props.games.to,
}));

const columns: ColumnDef<GameRow>[] = [
    col.primary<GameRow>('name', {
        label: trans('Name'),
        href: (game) => editGame(game.id),
        sortable: true,
    }),
    col.text<GameRow>('slug', { label: trans('Slug'), muted: true }),
    col.text<GameRow>('brandName', { label: trans('Brand'), muted: true }),
    col.number<GameRow>('modeCount', { label: trans('Modes') }),
    col.badge<GameRow>('isActive', {
        label: trans('Status'),
        variant: (game) => (game.isActive ? 'default' : 'outline'),
        text: (game) => (game.isActive ? trans('Active') : trans('Retired')),
    }),
];
</script>

<template>
    <Head :title="$t('Game catalogue')" />

    <div class="flex flex-col gap-6">
        <AdminPageHeader
            :title="$t('Game catalogue')"
            :description="
                $t(
                    'The games a brand plays with automated servers. Disciplines pick a game and a mode from this list.',
                )
            "
        />

        <DataTableToolbar
            :search="filters.search ?? ''"
            :per-page="filters.per_page ?? 15"
            :filters="filterDefs"
            :search-placeholder="$t('Search games…')"
            @update:search="setSearch"
            @update:per-page="setPerPage"
            @update:filter="setFilter"
        >
            <template #actions>
                <GameCreateDialog
                    :brands="props.brands"
                    :engines="props.engines"
                />
            </template>
        </DataTableToolbar>

        <DataTable
            data-test="games-table"
            :columns="columns"
            :data="props.games.data"
            :sorting="sorting"
            :pagination="pagination"
            :items-label="$t('games')"
            :empty="{ message: $t('No games yet — add the first one.') }"
            :allowed-sorts="filters.sortable"
            @update:sorting="onSortingChange"
            @update:page="setPage"
        />
    </div>
</template>
