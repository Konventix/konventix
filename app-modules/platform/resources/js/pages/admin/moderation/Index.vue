<script setup lang="ts">
import { Head, router } from '@inertiajs/vue3';
import type { ColumnDef } from '@tanstack/vue-table';
import { trans } from 'laravel-vue-i18n';
import { computed, h, ref } from 'vue';
import AdminPageHeader from '@/components/admin/AdminPageHeader.vue';
import { DataTable, col } from '@/components/admin/data-table';
import DataTableToolbar from '@/components/admin/DataTableToolbar.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { useConsoleSelection } from '@/composables/useConsoleSelection';
import type {
    DataTableFilterDef,
    DataTableFilters,
} from '@/composables/useDataTable';
import { useDataTable } from '@/composables/useDataTable';
import {
    seedSelectionFilters,
    useSelectionListFilters,
} from '@/composables/useSelectionListFilters';
import { formatDateTime } from '@/lib/datetime';
import type { RowAction } from '@/lib/rowActions';
import { index as moderationIndex } from '@/routes/admin/moderation';
import { moderate } from '@/routes/admin/moderation/comments';
import { resolve } from '@/routes/admin/moderation/targets';
import ModerationActionDialog from '../../../components/dialogs/ModerationActionDialog.vue';

/**
 * The one moderation queue (ADR-0076, D-INT-07): reported targets, one row
 * per target however many people reported it, and comments waiting for
 * approval. A decision on a reported target closes all its reports at once.
 * The event filter is optional and never defaults from the console
 * selection, so items without an event always show.
 */
type Row = Konventix.Platform.Data.Interactions.ModerationRowData;

interface PaginatedRows {
    data: Row[];
    current_page: number;
    last_page: number;
    per_page: number;
    total: number;
    from: number | null;
    to: number | null;
}

const props = defineProps<{
    rows: PaginatedRows;
    brands: { id: string; name: string }[];
    events: { id: string; name: string; brandId: string }[];
    filters: DataTableFilters & {
        kind: 'reports' | 'pending';
        brand: string | null;
        event: string | null;
    };
}>();

const selection = useConsoleSelection();

const { filters, setSearch, setFilter, setPerPage, setPage, navigate } =
    useDataTable(
        () => moderationIndex().url,
        seedSelectionFilters(props.filters, selection.value, false),
    );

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

const filterDefs = computed<DataTableFilterDef[]>(() => [
    ...selectionDefs.value,
    {
        name: 'event',
        label: trans('Events'),
        value: props.filters.event,
        options: props.events
            .filter(
                (event) =>
                    props.filters.brand === null ||
                    event.brandId === props.filters.brand,
            )
            .map((event) => ({ value: event.id, label: event.name })),
    },
]);

function changeFilter(name: string, value: string | null): void {
    if (name === 'brand') {
        filters.event = undefined;
    }

    onFilterChange(name, value);
}

const kinds = computed(() => [
    { value: 'reports', label: trans('Reports') },
    { value: 'pending', label: trans('Pending comments') },
]);

const pagination = computed(() => ({
    currentPage: props.rows.current_page,
    lastPage: props.rows.last_page,
    total: props.rows.total,
    from: props.rows.from,
    to: props.rows.to,
}));

const reasonLabels: Record<
    Konventix.Platform.Enums.ReportReason,
    () => string
> = {
    spam: () => trans('Spam'),
    abuse: () => trans('Insult or harassment'),
    personal_rights: () => trans('Violates my personal rights'),
    illegal: () => trans('Illegal content'),
    other: () => trans('Something else'),
};

function post(url: string, data: Record<string, string | string[]> = {}): void {
    router.post(url, data, { preserveScroll: true });
}

function decide(
    row: Row,
    decision: 'upheld' | 'dismissed',
    resolution:
        'hidden' | 'removed' | 'subject_removed' | 'fields_reset' | 'none',
    extra: { reason?: string; fields?: string[] } = {},
): void {
    post(resolve([row.module, row.type, row.id]).url, {
        brand_id: row.brandId,
        decision,
        resolution,
        ...(extra.reason ? { reason: extra.reason } : {}),
        ...(extra.fields?.length ? { fields: extra.fields } : {}),
    });
}

const dialog = ref<{ row: Row; mode: 'block' | 'reset' } | null>(null);

function confirmDialog(payload: { reason: string; fields: string[] }): void {
    const current = dialog.value;
    dialog.value = null;

    if (current === null) {
        return;
    }

    if (current.mode === 'reset') {
        decide(current.row, 'upheld', 'fields_reset', {
            reason: payload.reason,
            fields: payload.fields,
        });
    } else {
        decide(current.row, 'upheld', 'subject_removed', {
            reason: payload.reason,
        });
    }
}

function actionsFor(row: Row): RowAction[] {
    const subject = row.subjectLabel;

    if (row.kind === 'pending' && row.commentId !== null) {
        const commentId = row.commentId;

        return [
            {
                label: trans('Approve comment'),
                ariaLabel: trans('Approve comment on :subject', { subject }),
                inline: true,
                onSelect: () => post(moderate([commentId, 'approve']).url),
            },
            {
                label: trans('Remove'),
                ariaLabel: trans('Remove comment on :subject', { subject }),
                destructive: true,
                onSelect: () => post(moderate([commentId, 'remove']).url),
                confirm: {
                    title: trans('Remove this comment?'),
                    body: trans('A removed comment cannot be brought back.'),
                    confirmLabel: trans('Remove'),
                },
            },
        ];
    }

    const dismiss: RowAction = {
        label: trans('Dismiss'),
        ariaLabel: trans('Dismiss reports on :subject', { subject }),
        inline: true,
        onSelect: () => decide(row, 'dismissed', 'none'),
    };

    if (row.commentId !== null) {
        return [
            {
                label: trans('Hide'),
                ariaLabel: trans('Hide reported comment on :subject', {
                    subject,
                }),
                inline: true,
                onSelect: () => decide(row, 'upheld', 'hidden'),
            },
            dismiss,
            {
                label: trans('Remove comment'),
                ariaLabel: trans('Remove reported comment on :subject', {
                    subject,
                }),
                destructive: true,
                onSelect: () => decide(row, 'upheld', 'removed'),
                confirm: {
                    title: trans('Remove this comment?'),
                    body: trans('A removed comment cannot be brought back.'),
                    confirmLabel: trans('Remove comment'),
                },
            },
        ];
    }

    return [
        dismiss,
        {
            label: trans('Mark handled'),
            ariaLabel: trans('Mark reports on :subject as handled', {
                subject,
            }),
            onSelect: () => decide(row, 'upheld', 'none'),
        },
        ...(Object.keys(row.resettableFields).length > 0
            ? [
                  {
                      label: trans('Reset fields…'),
                      ariaLabel: trans('Reset fields on :subject', {
                          subject,
                      }),
                      onSelect: () => {
                          dialog.value = { row, mode: 'reset' };
                      },
                  } satisfies RowAction,
              ]
            : []),
        // A subject with its own wording (a profile is blocked, not removed)
        // asks for a reason in a dialog, which is its confirmation.
        ...(row.removable && row.removeLabel !== null
            ? [
                  {
                      label: row.removeLabel,
                      ariaLabel: trans(':action for :subject', {
                          action: row.removeLabel,
                          subject,
                      }),
                      onSelect: () => {
                          dialog.value = { row, mode: 'block' };
                      },
                  } satisfies RowAction,
              ]
            : row.removable
              ? [
                    {
                        label: trans('Remove :subject', { subject }),
                        destructive: true,
                        onSelect: () =>
                            decide(row, 'upheld', 'subject_removed'),
                        confirm: {
                            title: trans('Remove :subject?', { subject }),
                            body: trans(
                                'The reports are closed and the content is taken down.',
                            ),
                            confirmLabel: trans('Remove'),
                            cancelLabel: trans('Keep it'),
                        },
                    } satisfies RowAction,
                ]
              : []),
    ];
}

const columns = computed<ColumnDef<Row>[]>(() => [
    col.primary<Row>('subjectLabel', {
        label: trans('Reported item'),
        href: (row) => row.subjectUrl,
        external: true,
    }),
    col.custom<Row>('excerpt', {
        label: trans('Comment text'),
        cell: (row) =>
            h('div', { class: 'flex items-start gap-3' }, [
                row.thumbnailUrl
                    ? h('img', {
                          src: row.thumbnailUrl,
                          alt: '',
                          class: 'size-12 rounded object-cover',
                      })
                    : null,
                row.excerpt
                    ? h(
                          'span',
                          { class: 'line-clamp-3 text-text-muted' },
                          row.excerpt,
                      )
                    : null,
            ]),
    }),
    col.text<Row>('source', { label: trans('Source') }),
    col.text<Row>('brandName', { label: trans('Brand'), muted: true }),
    ...(props.filters.kind === 'reports'
        ? [
              col.custom<Row>('reasons', {
                  label: trans('Reasons'),
                  cell: (row) =>
                      h(
                          'div',
                          { class: 'flex flex-wrap gap-1' },
                          row.reasons.map((reason) =>
                              h(Badge, { variant: 'outline' }, () =>
                                  reasonLabels[reason](),
                              ),
                          ),
                      ),
              }),
              col.number<Row>('reportCount', { label: trans('Reports') }),
          ]
        : []),
    col.custom<Row>('since', {
        label: trans('Since'),
        cell: (row) => formatDateTime(row.since),
    }),
    col.actions<Row>(actionsFor, {
        label: (row) =>
            trans('Actions for :subject', { subject: row.subjectLabel }),
    }),
]);
</script>

<template>
    <Head :title="$t('Moderation')" />

    <div class="flex flex-col gap-6">
        <AdminPageHeader
            :title="$t('Moderation')"
            :description="
                $t(
                    'Reported content and comments waiting for approval, across everything the brands publish.',
                )
            "
        />

        <div class="flex gap-2" role="group" :aria-label="$t('Queue')">
            <Button
                v-for="kind in kinds"
                :key="kind.value"
                type="button"
                :variant="
                    props.filters.kind === kind.value ? 'default' : 'outline'
                "
                :aria-pressed="props.filters.kind === kind.value"
                @click="setFilter('kind', kind.value)"
            >
                {{ kind.label }}
            </Button>
        </div>

        <DataTableToolbar
            :show-search="false"
            :search="filters.search ?? ''"
            :per-page="filters.per_page ?? 15"
            :filters="filterDefs"
            :chips="chips"
            @update:search="setSearch"
            @update:per-page="setPerPage"
            @update:filter="changeFilter"
            @reset="onReset"
        />

        <DataTable
            data-test="moderation-table"
            :columns="columns"
            :data="props.rows.data"
            :sorting="[]"
            :pagination="pagination"
            :items-label="$t('items')"
            :empty="{ message: $t('Nothing to moderate.') }"
            :allowed-sorts="filters.sortable"
            @update:page="setPage"
        />

        <ModerationActionDialog
            :open="dialog !== null"
            :title="
                dialog?.mode === 'reset'
                    ? $t('Reset fields')
                    : (dialog?.row.removeLabel ?? '')
            "
            :description="
                dialog?.mode === 'reset'
                    ? $t(
                          'The chosen fields are emptied and the reports are closed. Tagline, status emoji and links belong to the account and are emptied on every brand; avatar and banner only on this brand. The person is told what you write here.',
                      )
                    : $t(
                          'The reports are closed. The person is told what you write here.',
                      )
            "
            :confirm-label="
                dialog?.mode === 'reset'
                    ? $t('Reset fields')
                    : (dialog?.row.removeLabel ?? '')
            "
            :fields="
                dialog?.mode === 'reset'
                    ? Object.entries(dialog.row.resettableFields).map(
                          ([key, label]) => ({ key, label }),
                      )
                    : null
            "
            :reason-required="dialog?.mode !== 'reset'"
            @close="dialog = null"
            @confirm="confirmDialog"
        />
    </div>
</template>
