<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import type { ColumnDef, SortingState } from '@tanstack/vue-table';
import { trans } from 'laravel-vue-i18n';
import { computed, ref } from 'vue';
import { DataTable, col } from '@/components/admin/data-table';
import InputError from '@/components/InputError.vue';
import type { BadgeVariants } from '@/components/ui/badge';
import type { Paginated } from '@/composables/useDataTable';
import {
    chat as chatInbox,
    create as createCompetition,
    edit as editCompetition,
    transition as transitionCompetition,
} from '@/routes/admin/competitions';
import { consoleStatusLabel, formatLabel } from '../public/labels';

type CompetitionRow = Konventix.Competition.Data.CompetitionRowData;

/**
 * The competitions list's table: one row per competition with its status,
 * entrants against the limit and the one forward move of the lifecycle
 * (design §4). A refused move shows above the table. Filtering, sorting and
 * paging stay with the page, which hears `update:sorting` and `update:page`.
 */
const props = defineProps<{
    competitions: Paginated<CompetitionRow>;
    /** The console user may open a competition's chat inbox (desk or community moderator). */
    canChatInbox?: boolean;
    sorting: SortingState;
    allowedSorts?: string[];
}>();

defineEmits<{
    'update:sorting': [next: SortingState];
    'update:page': [page: number];
}>();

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
        :allowed-sorts="allowedSorts"
        @update:sorting="$emit('update:sorting', $event)"
        @update:page="$emit('update:page', $event)"
    />
</template>
