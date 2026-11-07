<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { Plus } from '@lucide/vue';
import type { SortingState } from '@tanstack/vue-table';
import { trans } from 'laravel-vue-i18n';
import { computed } from 'vue';
import AdminPageHeader from '@/components/admin/AdminPageHeader.vue';
import DataTableToolbar from '@/components/admin/DataTableToolbar.vue';
import { Button } from '@/components/ui/button';
import type {
    DataTableFilterDef,
    DataTableFilters,
    Paginated,
} from '@/composables/useDataTable';
import { useDataTable } from '@/composables/useDataTable';
import {
    create as createCompetition,
    index as competitionsIndex,
} from '@/routes/admin/competitions';
import { competitionDemand } from '@/routes/admin/events';
import CompetitionsTable from '../../../components/admin/CompetitionsTable.vue';
import { consoleStatusLabel } from '../../../components/public/labels';

/**
 * The competitions of an event (design §9): status, entrants against the
 * limit, and the one thing to do next.
 *
 * "Next" is the lifecycle's forward arrow from where each competition stands
 * (design §4) — publish, close signup, start, finish. The backwards moves
 * (unpublish, reopen) and cancelling live on the competition's own screen,
 * where the consequence is spelled out; a list is the wrong place to cancel
 * a tournament from.
 *
 * The entrants count includes rosters that are still incomplete: they hold
 * their slot against the limit until the organizer fills or declines them.
 */
type CompetitionRow = Konventix.Competition.Data.CompetitionRowData;

const props = defineProps<{
    competitions: Paginated<CompetitionRow>;
    brands: { id: string; name: string }[];
    events: { id: string; name: string; brandId: string }[];
    options: { status: string[] };
    /** The console user may open a competition's chat inbox (desk or community moderator). */
    canChatInbox?: boolean;
    filters: DataTableFilters & {
        brand: string | null;
        event: string | null;
        status: string | null;
    };
}>();

const { filters, setSearch, setFilter, toggleSort, setPerPage, setPage } =
    useDataTable(() => competitionsIndex().url, props.filters);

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
        name: 'event',
        label: trans('Events'),
        value: props.filters.event,
        options: props.events.map((event) => ({
            value: event.id,
            label: event.name,
        })),
    },
    {
        name: 'status',
        label: trans('Competitions'),
        value: props.filters.status,
        options: props.options.status.map((status) => ({
            value: status,
            label: consoleStatusLabel(status),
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
</script>

<template>
    <Head :title="$t('Competitions')" />

    <div class="flex flex-col gap-6">
        <AdminPageHeader
            :title="$t('Competitions')"
            :description="
                $t(
                    'The event\'s tournament programme, and where each contest stands',
                )
            "
        >
            <!-- D-CMP-45: the demand overview is per event, so it needs one picked. -->
            <Button v-if="props.filters.event" variant="outline" as-child>
                <Link :href="competitionDemand(props.filters.event).url">
                    {{ $t('Demand overview') }}
                </Link>
            </Button>
            <Button as-child>
                <Link :href="createCompetition().url">
                    <Plus class="size-4" />
                    {{ $t('New competition') }}
                </Link>
            </Button>
        </AdminPageHeader>

        <DataTableToolbar
            :search="filters.search ?? ''"
            :per-page="filters.per_page ?? 15"
            :filters="filterDefs"
            :search-placeholder="$t('Search competitions…')"
            @update:search="setSearch"
            @update:per-page="setPerPage"
            @update:filter="setFilter"
        />

        <CompetitionsTable
            :competitions="props.competitions"
            :can-chat-inbox="props.canChatInbox"
            :sorting="sorting"
            :allowed-sorts="filters.sortable"
            @update:sorting="onSortingChange"
            @update:page="setPage"
        />
    </div>
</template>
