<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { ArrowLeft, Download, Printer } from '@lucide/vue';
import type { SortingState } from '@tanstack/vue-table';
import { trans } from 'laravel-vue-i18n';
import { computed, ref } from 'vue';
import AdminPageHeader from '@/components/admin/AdminPageHeader.vue';
import { DataTable } from '@/components/admin/data-table';
import DataTableToolbar from '@/components/admin/DataTableToolbar.vue';
import { Button } from '@/components/ui/button';
import { useDataTable } from '@/composables/useDataTable';
import type {
    DataTableFilterDef,
    DataTableFilters,
} from '@/composables/useDataTable';
import type { Paginated } from '@/composables/useDataTable';
import { show as showEvent } from '@/routes/admin/events';
import {
    exportMethod as exportAttendees,
    index as attendeesIndex,
    print as printAttendees,
} from '@/routes/admin/events/attendees';
import AttendeeA6Buttons from '../../../components/attendees/AttendeeA6Buttons.vue';
import CheckInDialog from '../../../components/attendees/CheckInDialog.vue';
import CheckOutDialog from '../../../components/attendees/CheckOutDialog.vue';
import {
    attendeeColumns,
    attendeeListRows,
} from '../../../components/attendees/columns';
import type {
    AttendeeListRow,
    AttendeeRow,
} from '../../../components/attendees/columns';
import ReprintLabelDialog from '../../../components/attendees/ReprintLabelDialog.vue';

/**
 * The attendee list of one event (attendee-list design §4.1, §4.2, #329):
 * one row per ticket, one search over every listed field, and the
 * filters (presence, ticket state, ticket type, seat category) as toolbar selects declared once on the server
 * (`AttendeeListQuery::FILTERS`) and once here (`.ai/rules/pages.md`).
 */
const props = defineProps<{
    event: { id: string; name: string };
    attendees: Paginated<AttendeeRow>;
    filters: DataTableFilters & {
        presence: string | null;
        view: string | null;
        ticket_type: string | null;
        seat_type: string | null;
    };
    /** The ticket types and seat categories of this event, for the two filters. */
    ticketTypes: string[];
    seatTypes: { id: string; name: string }[];
    canPrintBadge: boolean;
    /** The event's usable label stations for "Reprint label"; empty without `print-badge` (#655). */
    labelStations: Konventix.Admission.Data.LabelStationOptionData[];
    /**
     * No day of the event's calendar covers now: every check-in state is the
     * last one known, not today's, and nobody can be checked in or out.
     */
    outsideEventDay: boolean;
}>();

const { filters, setSearch, setFilter, toggleSort, setPerPage, setPage } =
    useDataTable(() => attendeesIndex(props.event.id).url, {
        ...props.filters,
    });

const filterDefs = computed<DataTableFilterDef[]>(() => [
    {
        name: 'presence',
        label: trans('Attendees'),
        value: props.filters.presence,
        options: [
            { value: 'in', label: trans('Checked in') },
            { value: 'not_in', label: trans('Not checked in') },
        ],
    },
    {
        name: 'view',
        label: trans('Tickets'),
        value: props.filters.view,
        options: [
            { value: 'unassigned', label: trans('Unassigned') },
            { value: 'revoked', label: trans('Revoked') },
        ],
    },
    {
        name: 'ticket_type',
        label: trans('Ticket types'),
        value: props.filters.ticket_type,
        options: props.ticketTypes.map((type) => ({
            value: type,
            label: type,
        })),
    },
    {
        name: 'seat_type',
        label: trans('Seat categories'),
        value: props.filters.seat_type,
        options: props.seatTypes.map((type) => ({
            value: type.id,
            label: type.name,
        })),
    },
]);

const emptyMessage = computed(() =>
    props.filters.search ||
    props.filters.presence ||
    props.filters.view ||
    props.filters.ticket_type ||
    props.filters.seat_type
        ? trans('No ticket matches this search and these filters.')
        : trans('No tickets for this event yet.'),
);

// The two console writes open one dialog each, owned by the page: the row
// menu (`col.actions`) only says which ticket.
const checkingIn = ref<AttendeeListRow | null>(null);
const checkingOut = ref<AttendeeListRow | null>(null);
const reprinting = ref<AttendeeListRow | null>(null);

const columns = attendeeColumns({
    onCheckIn: (row) => (checkingIn.value = row),
    onCheckOut: (row) => (checkingOut.value = row),
    // Only with a printer to send it to (#655).
    ...(props.canPrintBadge && props.labelStations.length > 0
        ? { onReprintLabel: (row: AttendeeListRow) => (reprinting.value = row) }
        : {}),
});

const rows = computed(() => attendeeListRows(props.attendees.data));

const sorting = computed<SortingState>(() =>
    filters.sort ? [{ id: filters.sort, desc: filters.dir === 'desc' }] : [],
);

function onSortingChange(next: SortingState): void {
    if (next.length > 0) {
        toggleSort(next[0].id);
    }
}

// The print view and the CSV take the list's search and filters, but only the
// orders a paper list has: seat, else name (#103).
const paperQuery = computed(() => {
    const query: Record<string, string> = {};

    for (const name of [
        'search',
        'presence',
        'view',
        'ticket_type',
        'seat_type',
    ] as const) {
        const value = filters[name];

        if (typeof value === 'string' && value !== '') {
            query[name] = value;
        }
    }

    const bySeat = filters.sort === 'seat';

    query.sort = bySeat ? 'seat' : 'name';

    // The direction only means something on the orders the paper list has.
    if ((bySeat || filters.sort === 'name') && filters.dir === 'desc') {
        query.dir = 'desc';
    }

    return query;
});

const printUrl = computed(
    () => printAttendees(props.event.id, { query: paperQuery.value }).url,
);

const exportUrl = computed(
    () => exportAttendees(props.event.id, { query: paperQuery.value }).url,
);

const pagination = computed(() => ({
    currentPage: props.attendees.current_page,
    lastPage: props.attendees.last_page,
    total: props.attendees.total,
    from: props.attendees.from,
    to: props.attendees.to,
}));
</script>

<template>
    <Head :title="$t('Attendees · :event', { event: event.name })" />

    <div class="flex flex-col gap-6">
        <AdminPageHeader
            :title="$t('Attendees')"
            :description="
                $t(
                    ':event — every ticket, who holds it, and whether they are in today',
                    { event: event.name },
                )
            "
        >
            <Button as-child variant="outline" size="sm">
                <a :href="exportUrl" data-test="attendees-export-link">
                    <Download class="size-4" />
                    {{ $t('Export CSV') }}
                </a>
            </Button>
            <Button as-child variant="outline" size="sm">
                <a
                    :href="printUrl"
                    target="_blank"
                    rel="noopener"
                    data-test="attendees-print-link"
                >
                    <Printer class="size-4" />
                    {{ $t('Print list') }}
                </a>
            </Button>
            <AttendeeA6Buttons
                v-if="canPrintBadge"
                :event-id="event.id"
                :query="paperQuery"
            />
            <Button as-child variant="outline" size="sm">
                <Link :href="showEvent(event.id).url">
                    <ArrowLeft class="size-4" />
                    {{ $t('Event') }}
                </Link>
            </Button>
        </AdminPageHeader>

        <p
            v-if="props.outsideEventDay"
            role="status"
            class="rounded-lg border border-border bg-subtle px-3 py-2 text-sm text-text-muted"
            data-test="attendees-outside-event-day"
        >
            {{
                $t(
                    "No event day covers today. The check-in column shows each ticket's last known state, and nobody can be checked in or out until the next event day.",
                )
            }}
        </p>

        <DataTableToolbar
            :search="filters.search ?? ''"
            :per-page="filters.per_page ?? 25"
            :filters="filterDefs"
            :search-placeholder="
                $t(
                    'Search by name, username, email, ticket, registration or type…',
                )
            "
            @update:search="setSearch"
            @update:per-page="setPerPage"
            @update:filter="setFilter"
        />

        <DataTable
            data-test="attendees-table"
            :columns="columns"
            :data="rows"
            :get-row-id="(row: AttendeeListRow) => row.admissionId"
            :sorting="sorting"
            :pagination="pagination"
            :items-label="$t('tickets')"
            :empty="{ message: emptyMessage }"
            :allowed-sorts="filters.sortable"
            @update:sorting="onSortingChange"
            @update:page="setPage"
        />

        <CheckInDialog
            v-if="checkingIn !== null"
            :open="true"
            :ticket="checkingIn"
            @update:open="checkingIn = null"
        />
        <CheckOutDialog
            v-if="checkingOut !== null"
            :open="true"
            :ticket="checkingOut"
            @update:open="checkingOut = null"
        />
        <ReprintLabelDialog
            v-if="reprinting !== null"
            :open="true"
            :ticket="{
                admissionId: reprinting.admissionId,
                name: reprinting.name,
            }"
            :stations="labelStations"
            @update:open="reprinting = null"
        />
    </div>
</template>
