<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';
import { Plus } from '@lucide/vue';
import type { ColumnDef, SortingState } from '@tanstack/vue-table';
import { trans } from 'laravel-vue-i18n';
import { computed, ref } from 'vue';
import AdminPageHeader from '@/components/admin/AdminPageHeader.vue';
import { DataTable, col } from '@/components/admin/data-table';
import DataTableToolbar from '@/components/admin/DataTableToolbar.vue';
import InputError from '@/components/InputError.vue';
import type { BadgeVariants } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import type {
    DataTableFilterDef,
    DataTableFilters,
} from '@/composables/useDataTable';
import { useDataTable } from '@/composables/useDataTable';
import {
    create as createCompetition,
    chat as chatInbox,
    edit as editCompetition,
    index as competitionsIndex,
    transition as transitionCompetition,
} from '@/routes/admin/competitions';
import { competitionDemand } from '@/routes/admin/events';
import {
    consoleStatusLabel,
    formatLabel,
} from '../../../components/public/labels';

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

interface PaginatedCompetitions {
    data: CompetitionRow[];
    current_page: number;
    last_page: number;
    per_page: number;
    total: number;
    from: number | null;
    to: number | null;
}

const props = defineProps<{
    competitions: PaginatedCompetitions;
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

const pagination = computed(() => ({
    currentPage: props.competitions.current_page,
    lastPage: props.competitions.last_page,
    total: props.competitions.total,
    from: props.competitions.from,
    to: props.competitions.to,
}));

/** A state is never told by colour alone — the word is always there too. */
const statusVariants: Record<string, BadgeVariants['variant']> = {
    draft: 'outline',
    published: 'secondary',
    signup_closed: 'secondary',
    running: 'default',
    finished: 'outline',
    cancelled: 'destructive',
};

/**
 * A refused move — most often "Start" with no draw, an incomplete roster
 * left, or an undrawn first stage — comes back on `status`, and is shown
 * above the list with the competition it was about (final review, part 3,
 * I3). Before, the click did nothing visible.
 */
const moveError = ref<string | undefined>(undefined);

function move(row: CompetitionRow): void {
    const status = row.nextStatus;

    if (status === null) {
        return;
    }

    moveError.value = undefined;

    router.post(
        transitionCompetition(row.id).url,
        { status },
        {
            preserveScroll: true,
            onError: (errors) => {
                moveError.value =
                    errors.status === undefined
                        ? undefined
                        : `${row.name}: ${errors.status}`;
            },
        },
    );
}

const columns: ColumnDef<CompetitionRow>[] = [
    col.primary<CompetitionRow>('name', {
        label: trans('Name'),
        href: (row) => editCompetition(row.id),
        sortable: true,
    }),
    col.text<CompetitionRow>('eventName', {
        label: trans('Event'),
        muted: true,
    }),
    col.text<CompetitionRow>('disciplineName', {
        label: trans('Discipline'),
        muted: true,
    }),
    col.text<CompetitionRow>('stageFormat', {
        label: trans('Format'),
        muted: true,
        text: (row) => formatLabel(row.stageFormat),
    }),
    col.badge<CompetitionRow>('status', {
        label: trans('Status'),
        sortable: true,
        variant: (row) => statusVariants[row.status] ?? 'outline',
        text: (row) => consoleStatusLabel(row.status),
    }),
    col.custom<CompetitionRow>('entrants', {
        label: trans('Entrants'),
        cell: (row) => `${row.entrants} / ${row.maxEntrants ?? '∞'}`,
    }),
    col.date<CompetitionRow>('startsAt', {
        label: trans('Starts'),
        sortable: true,
        sortKey: 'starts_at',
    }),
    // The lifecycle's forward arrow is the row's one inline action; it is
    // left out where the competition has no next step.
    // The lifecycle's forward arrow is the row's one inline action; it is
    // left out where the competition has no next step. "Finish" is the one
    // move nothing comes back from (`Finished` is terminal), so it is a
    // destructive action: in the menu, behind a confirmation.
    col.actions<CompetitionRow>(
        (row) => {
            // A community moderator has no desk, but the chat inbox opens
            // for them: this is their way in (#429).
            const chat = props.canChatInbox
                ? [
                      {
                          label: trans('Chat inbox'),
                          onSelect: () => {
                              router.visit(chatInbox(row.id).url);
                          },
                      },
                  ]
                : [];

            if (row.nextStatus === null) {
                return chat;
            }

            const label = row.nextLabel ?? '';

            if (row.nextStatus === 'finished') {
                return [
                    {
                        label: label || trans('Finish'),
                        destructive: true as const,
                        confirm: {
                            title: trans('Finish :name?', { name: row.name }),
                            body: trans(
                                'The standings become final and nothing moves from here. Open matches stay unplayed.',
                            ),
                            confirmLabel: label || trans('Finish'),
                            cancelLabel: trans('Keep it running'),
                        },
                        onSelect: () => {
                            void move(row);
                        },
                    },
                    ...chat,
                ];
            }

            return [
                {
                    label,
                    inline: true,
                    onSelect: () => {
                        void move(row);
                    },
                },
                ...chat,
            ];
        },
        {
            label: (row) => trans('More actions for :name', { name: row.name }),
        },
    ),
];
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

        <InputError :message="moveError" role="alert" />

        <DataTable
            data-test="competitions-table"
            :columns="columns"
            :data="props.competitions.data"
            :sorting="sorting"
            :pagination="pagination"
            :items-label="$t('competitions')"
            :empty="{
                message: $t(
                    'No competitions yet — create one per contest of this event.',
                ),
                action: {
                    label: $t('New competition'),
                    href: createCompetition(),
                },
            }"
            :allowed-sorts="filters.sortable"
            @update:sorting="onSortingChange"
            @update:page="setPage"
        />
    </div>
</template>
