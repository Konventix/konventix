<script setup lang="ts">
import { Head, Link, usePoll } from '@inertiajs/vue3';
import type { ColumnDef, SortingState } from '@tanstack/vue-table';
import { trans } from 'laravel-vue-i18n';
import { computed, h } from 'vue';
import AdminPageHeader from '@/components/admin/AdminPageHeader.vue';
import { DataTable, col } from '@/components/admin/data-table';
import DataTableToolbar from '@/components/admin/DataTableToolbar.vue';
import { Badge } from '@/components/ui/badge';
import { useConsoleSelection } from '@/composables/useConsoleSelection';
import type {
    DataTableFilterDef,
    DataTableFilters,
    Paginated,
} from '@/composables/useDataTable';
import { useDataTable } from '@/composables/useDataTable';
import {
    seedSelectionFilters,
    useSelectionListFilters,
} from '@/composables/useSelectionListFilters';
import {
    index as sessionsIndex,
    show as showSession,
} from '@/routes/admin/game-ops/sessions';
import {
    failureReasonLabel,
    providerLabel,
    sessionStateLabel,
    sessionStateVariant,
} from '../../../../lib/labels';

/**
 * The desk's GameOps sessions (spec §11): one row per scheduled match the
 * module automates, with its state, health, the server it has and why it
 * needs the desk. Brand, event and state are toolbar filters declared once
 * on the backend and once here (.ai/rules/pages.md). Reloads the rows every
 * 15 seconds while the tab is visible; `keepAlive: false` lets Inertia stop
 * polling in a background tab.
 */
type SessionRow = Konventix.GameOps.Data.SessionRowData;

const props = defineProps<{
    sessions: Paginated<SessionRow>;
    brands: { id: string; name: string }[];
    events: { id: string; name: string; brandId: string }[];
    filters: DataTableFilters & {
        brand: string | null;
        event: string | null;
        state: string | null;
    };
}>();

usePoll(15_000, { only: ['sessions'] }, { keepAlive: false });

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
    () => sessionsIndex().url,
    seedSelectionFilters(props.filters, selection.value, true),
);

// D-SEL-01: brand and event default to the console selection; the event
// options follow the brand filter.
const { selectionDefs, chips, onFilterChange, onReset } =
    useSelectionListFilters({
        table: { filters, setFilter, navigate },
        selection,
        echoed: () => props.filters,
        brands: () => props.brands,
        events: () =>
            props.events.filter(
                (event) =>
                    props.filters.brand === null ||
                    event.brandId === props.filters.brand,
            ),
        labels: {
            brands: trans('Brands'),
            events: trans('Events'),
            allBrands: trans('All brands'),
            allEvents: trans('All events'),
        },
    });

const stateValues = [
    'waiting',
    'provisioning',
    'configuring',
    'live',
    'failed',
    'ended',
    'cancelled',
];

const filterDefs = computed<DataTableFilterDef[]>(() => [
    ...selectionDefs.value,
    {
        name: 'state',
        label: trans('State'),
        value: props.filters.state,
        options: stateValues.map((state) => ({
            value: state,
            label: sessionStateLabel(state),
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
    currentPage: props.sessions.current_page,
    lastPage: props.sessions.last_page,
    total: props.sessions.total,
    from: props.sessions.from,
    to: props.sessions.to,
}));

const columns: ColumnDef<SessionRow>[] = [
    col.primary<SessionRow>('label', {
        label: trans('Match'),
        href: (session) => showSession(session.id),
        sub: (session) => session.gameLabel || null,
    }),
    col.text<SessionRow>('eventName', {
        label: trans('Event'),
        muted: true,
        text: (session) => session.eventName ?? '—',
    }),
    col.date<SessionRow>('scheduledAt', {
        label: trans('Scheduled'),
        sortable: true,
        sortKey: 'scheduled_at',
    }),
    col.badge<SessionRow>('state', {
        label: trans('State'),
        sortable: true,
        variant: (session) => sessionStateVariant(session.state),
        text: (session) => sessionStateLabel(session.state),
    }),
    col.custom<SessionRow>('health', {
        label: trans('Health'),
        cell: (session) =>
            session.unhealthy
                ? h(Badge, { variant: 'destructive' }, () =>
                      trans('No sign from TMT2'),
                  )
                : h(
                      'span',
                      { class: 'text-text-muted' },
                      failureReasonLabel(session.failureReason) ?? '—',
                  ),
    }),
    col.text<SessionRow>('provider', {
        label: trans('Server'),
        muted: true,
        text: (session) => providerLabel(session.provider),
    }),
    col.text<SessionRow>('endpoint', {
        label: trans('Address'),
        mono: true,
        text: (session) => session.endpoint ?? '—',
    }),
    col.date<SessionRow>('expiresAt', { label: trans('Server until') }),
    // #818: straight to the match on the tournament desk.
    col.custom<SessionRow>('deskUrl', {
        label: trans('Desk'),
        cell: (session) =>
            session.deskUrl
                ? h(
                      Link,
                      {
                          href: session.deskUrl,
                          class: 'text-sm text-accent underline underline-offset-4',
                          'data-test': 'session-row-desk-link',
                      },
                      () => trans('Desk'),
                  )
                : h('span', { class: 'text-text-muted' }, '—'),
    }),
];
</script>

<template>
    <Head :title="$t('Game sessions')" />

    <div class="flex flex-col gap-6">
        <AdminPageHeader
            :title="$t('Game sessions')"
            :description="
                $t(
                    'Every scheduled match GameOps runs a server for. Matches that need the desk show why.',
                )
            "
        />

        <DataTableToolbar
            :search="filters.search ?? ''"
            :per-page="filters.per_page ?? 15"
            :filters="filterDefs"
            :chips="chips"
            :search-placeholder="$t('Search teams…')"
            @update:search="setSearch"
            @update:per-page="setPerPage"
            @update:filter="onFilterChange"
            @reset="onReset"
        />

        <DataTable
            data-test="game-ops-sessions-table"
            :columns="columns"
            :data="props.sessions.data"
            :sorting="sorting"
            :pagination="pagination"
            :items-label="$t('sessions')"
            :empty="{
                message: $t(
                    'No sessions yet. They appear when a scheduled match of a GameOps game has both sides.',
                ),
            }"
            :allowed-sorts="filters.sortable"
            @update:sorting="onSortingChange"
            @update:page="setPage"
        />
    </div>
</template>
