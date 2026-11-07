<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import type { ColumnDef } from '@tanstack/vue-table';
import { trans } from 'laravel-vue-i18n';
import { computed, h, ref } from 'vue';
import AdminPageHeader from '@/components/admin/AdminPageHeader.vue';
import { DataTable, col } from '@/components/admin/data-table';
import DataTableToolbar from '@/components/admin/DataTableToolbar.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { useConsoleSelection } from '@/composables/useConsoleSelection';
import { useDataTable } from '@/composables/useDataTable';
import type {
    DataTableFilterDef,
    DataTableFilters,
} from '@/composables/useDataTable';
import type { Paginated } from '@/composables/useDataTable';
import {
    seedSelectionFilters,
    useSelectionListFilters,
} from '@/composables/useSelectionListFilters';
import { formatDateTime } from '@/lib/datetime';
import type { RowAction } from '@/lib/rowActions';
import { index as moderationIndex } from '@/routes/admin/moderation';
import ModerationDecisionDialog from '../../../components/admin/moderation/ModerationDecisionDialog.vue';
import type { ModerationRow } from '../../../components/admin/moderation/moderationDecisions';
import { moderationRowActions } from '../../../components/admin/moderation/moderationRowActions';

/**
 * The one moderation queue (ADR-0076, D-INT-07): reported targets, one row
 * per target however many people reported it, and comments waiting for
 * approval. A decision on a reported target closes all its reports at once.
 * The event filter is optional and never defaults from the console
 * selection, so items without an event always show.
 */
type Row = ModerationRow;

const props = defineProps<{
    rows: Paginated<Row>;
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

const decisionDialog = ref<InstanceType<
    typeof ModerationDecisionDialog
> | null>(null);

function actionsFor(row: Row): RowAction[] {
    return moderationRowActions(row, (target, mode) =>
        decisionDialog.value?.open(target, mode),
    );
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

        <ModerationDecisionDialog ref="decisionDialog" />
    </div>
</template>
