<script setup lang="ts">
import { Head, router } from '@inertiajs/vue3';
import { Flag } from '@lucide/vue';
import type { ColumnDef, SortingState } from '@tanstack/vue-table';
import { trans } from 'laravel-vue-i18n';
import { computed, h } from 'vue';
import AdminPageHeader from '@/components/admin/AdminPageHeader.vue';
import { DataTable, col } from '@/components/admin/data-table';
import DataTableToolbar from '@/components/admin/DataTableToolbar.vue';
import type { BadgeVariants } from '@/components/ui/badge';
import { TableLink } from '@/components/ui/table';
import { useConsoleSelection } from '@/composables/useConsoleSelection';
import type {
    DataTableFilterDef,
    DataTableFilters,
} from '@/composables/useDataTable';
import { seedSelectionFilter, useDataTable } from '@/composables/useDataTable';
import { edit as editEntry } from '@/routes/admin/content';
import {
    index as commentsIndex,
    moderate as moderateComment,
} from '@/routes/admin/content/comments';
import { commentStateLabel } from '../../../../lib/labels';

/**
 * The moderation queue. It opens on "needs attention" — pending plus anything
 * reported — rather than on every comment ever posted, because a flat list of
 * all comments is an archive, not a tool.
 *
 * Reject and hide are separate buttons on purpose: rejecting turns down a
 * submission nobody saw, hiding removes something that was already public,
 * and a moderator reviewing their own history needs to know which they did.
 *
 * Authors are named, not spelled out as ULIDs: the name comes from Content's
 * own author read model and the link points at Identity's account page.
 */
type CommentRow = {
    id: string;
    entryId: string;
    entryTitle: string;
    authorName: string;
    /** Identity's account page for this author. */
    authorUrl: string;
    body: string;
    state: Konventix.Content.Enums.CommentState;
    reportCount: number;
    reactionCount: number;
    postedAt: string | null;
    moderatedAt: string | null;
};

interface PaginatedComments {
    data: CommentRow[];
    current_page: number;
    last_page: number;
    per_page: number;
    total: number;
    from: number | null;
    to: number | null;
}

const props = defineProps<{
    comments: PaginatedComments;
    brands: { id: string; name: string }[];
    states: Konventix.Content.Enums.CommentState[];
    filters: DataTableFilters & {
        brand: string | null;
        state: string | null;
    };
}>();

const selection = useConsoleSelection();

const { filters, setSearch, setFilter, toggleSort, setPerPage, setPage } =
    useDataTable(() => commentsIndex().url, {
        ...props.filters,
        // An absent `state` means "the queue", so a cleared state filter has
        // to keep sending `all` — the same reason `seedSelectionFilter`
        // exists for the brand, with a constant default instead of a pick.
        state: props.filters.state ?? 'all',
        brand: seedSelectionFilter(
            props.filters.brand,
            selection.value?.brandId,
        ),
    });

/**
 * `attention` is not a `CommentState` — it is the queue, and this list's
 * default — so it sits among the states as its own option, and `clearValue`
 * makes "All comments" survive the next search instead of falling back to
 * the queue. The brand filter defaults to the console selection the same way.
 */
const filterDefs = computed<DataTableFilterDef[]>(() => [
    {
        name: 'state',
        label: trans('Comments'),
        value: props.filters.state,
        options: [
            { value: 'attention', label: trans('Needs attention') },
            ...props.states.map((state) => ({
                value: state,
                label: commentStateLabel(state),
            })),
        ],
        clearValue: 'all',
    },
    {
        name: 'brand',
        label: trans('Brands'),
        value: props.filters.brand,
        options: props.brands.map((brand) => ({
            value: brand.id,
            label: brand.name,
        })),
        clearValue: 'all',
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
    currentPage: props.comments.current_page,
    lastPage: props.comments.last_page,
    total: props.comments.total,
    from: props.comments.from,
    to: props.comments.to,
}));

const stateVariants: Record<
    Konventix.Content.Enums.CommentState,
    BadgeVariants['variant']
> = {
    pending: 'default',
    approved: 'secondary',
    rejected: 'destructive',
    hidden: 'outline',
};

function moderate(
    comment: CommentRow,
    state: Konventix.Content.Enums.CommentState,
): void {
    router.post(
        moderateComment(comment.id).url,
        { state },
        { preserveScroll: true },
    );
}

const columns: ColumnDef<CommentRow>[] = [
    col.custom<CommentRow>('comment', {
        label: trans('Comment'),
        cell: (comment) =>
            h('div', { class: 'flex max-w-xl flex-col gap-1' }, [
                h('p', { class: 'text-sm whitespace-pre-line' }, comment.body),
                h(
                    'div',
                    {
                        class: 'flex items-center gap-2 text-xs text-text-muted',
                    },
                    [
                        h(
                            TableLink,
                            { href: editEntry(comment.entryId) },
                            () => comment.entryTitle,
                        ),
                        h('span', '·'),
                        h(
                            TableLink,
                            { href: comment.authorUrl },
                            () => comment.authorName,
                        ),
                    ],
                ),
            ]),
    }),
    col.badge<CommentRow>('state', {
        label: trans('State'),
        sortable: true,
        variant: (comment) => stateVariants[comment.state] ?? 'outline',
        text: (comment) => commentStateLabel(comment.state),
    }),
    col.custom<CommentRow>('reportCount', {
        label: trans('Reports'),
        sortable: true,
        sortKey: 'report_count',
        cell: (comment) =>
            comment.reportCount > 0
                ? h(
                      'span',
                      { class: 'inline-flex items-center gap-1 text-danger' },
                      [
                          h(Flag, { class: 'size-3.5' }),
                          String(comment.reportCount),
                      ],
                  )
                : h('span', { class: 'text-text-muted' }, '—'),
    }),
    col.number<CommentRow>('reactionCount', {
        label: trans('Likes'),
        sortable: true,
        sortKey: 'reaction_count',
    }),
    col.date<CommentRow>('postedAt', {
        label: trans('Posted'),
        sortable: true,
        sortKey: 'created_at',
    }),
    col.actions<CommentRow>(
        (comment) => [
            ...(comment.state !== 'approved'
                ? [
                      {
                          label: trans('Approve'),
                          inline: true,
                          onSelect: () => moderate(comment, 'approved'),
                      },
                  ]
                : []),
            ...(comment.state === 'pending'
                ? [
                      {
                          label: trans('Reject'),
                          inline: true,
                          onSelect: () => moderate(comment, 'rejected'),
                      },
                  ]
                : []),
            ...(comment.state !== 'hidden' && comment.state !== 'pending'
                ? [
                      {
                          label: trans('Hide'),
                          destructive: true as const,
                          confirm: {
                              title: trans('Hide this comment?'),
                              body: trans(
                                  'Readers no longer see it. You can approve it again later.',
                              ),
                              confirmLabel: trans('Hide'),
                          },
                          onSelect: () => moderate(comment, 'hidden'),
                      },
                  ]
                : []),
        ],
        {
            label: (comment) =>
                trans('More actions for :name', { name: comment.authorName }),
        },
    ),
];
</script>

<template>
    <Head :title="$t('Comments')" />

    <div class="flex flex-col gap-6">
        <AdminPageHeader
            :title="$t('Comments')"
            :description="$t('Moderation queue across every brand')"
        />

        <DataTableToolbar
            :search="filters.search ?? ''"
            :per-page="filters.per_page ?? 15"
            :filters="filterDefs"
            :search-placeholder="$t('Search comment text…')"
            @update:search="setSearch"
            @update:per-page="setPerPage"
            @update:filter="setFilter"
        />

        <DataTable
            data-test="comments-table"
            :columns="columns"
            :data="props.comments.data"
            :sorting="sorting"
            :pagination="pagination"
            :items-label="$t('comments')"
            :empty="{ message: $t('Nothing to moderate.') }"
            :allowed-sorts="filters.sortable"
            @update:sorting="onSortingChange"
            @update:page="setPage"
        />
    </div>
</template>
