<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { ArrowLeft, Printer } from '@lucide/vue';
import { trans } from 'laravel-vue-i18n';
import { computed } from 'vue';
import { Button } from '@/components/ui/button';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import { formatDateTime } from '@/lib/datetime';
import {
    index as attendeesIndex,
    print as printAttendees,
} from '@/routes/admin/events/attendees';
import PrintShell from '../../../components/attendees/PrintShell.vue';

/**
 * The attendee list as a sheet for the door or the hall (#103): every ticket
 * of the current search, filters and order on one page, with a box to tick.
 * The toolbar and the page's own chrome vanish in print; the table stays.
 */
type AttendeeRow = Konventix.Admission.Data.AttendeeRowData;

const props = defineProps<{
    event: { id: string; name: string };
    rows: AttendeeRow[];
    sort: 'name' | 'seat';
    dir: 'asc' | 'desc';
    filters: Record<string, string | null>;
    outsideEventDay: boolean;
}>();

defineOptions({ layout: PrintShell });

/** The current query with one thing changed, for the sort links. */
function printUrl(sort: 'name' | 'seat'): string {
    const query: Record<string, string> = { sort };

    for (const [name, value] of Object.entries(props.filters)) {
        if (value !== null && value !== '') {
            query[name] = value;
        }
    }

    return printAttendees(props.event.id, { query }).url;
}

const backUrl = computed(() => {
    const query: Record<string, string> = {};

    for (const [name, value] of Object.entries(props.filters)) {
        if (value !== null && value !== '') {
            query[name] = value;
        }
    }

    return attendeesIndex(props.event.id, { query }).url;
});

function printPage(): void {
    window.print();
}

function checkInText(row: AttendeeRow): string {
    switch (row.checkIn.direction) {
        case 'in':
            return `${trans('In')} · ${formatDateTime(row.checkIn.at)}`;
        case 'out':
            return `${trans('Out')} · ${formatDateTime(row.checkIn.at)}`;
        default:
            return trans('Not yet');
    }
}

function nameText(row: AttendeeRow): string {
    if (row.holderUserId === null) {
        return trans('Unassigned');
    }

    return row.holderName ?? trans('Unnamed holder');
}
</script>

<template>
    <Head :title="$t('Attendees · :event', { event: event.name })" />

    <div class="mx-auto flex max-w-5xl flex-col gap-4">
        <div
            class="flex flex-wrap items-center justify-between gap-2 print:hidden"
            data-test="attendees-print-toolbar"
        >
            <Button as-child variant="outline" size="sm">
                <Link :href="backUrl">
                    <ArrowLeft class="size-4" />
                    {{ $t('Attendees') }}
                </Link>
            </Button>
            <div class="flex flex-wrap items-center gap-2">
                <span class="text-sm text-text-muted">{{ $t('Sort by') }}</span>
                <Button
                    as-child
                    size="sm"
                    :variant="sort === 'seat' ? 'secondary' : 'outline'"
                >
                    <Link :href="printUrl('seat')">{{ $t('Seat') }}</Link>
                </Button>
                <Button
                    as-child
                    size="sm"
                    :variant="sort === 'name' ? 'secondary' : 'outline'"
                >
                    <Link :href="printUrl('name')">{{ $t('Name') }}</Link>
                </Button>
                <Button
                    size="sm"
                    data-test="attendees-print-button"
                    @click="printPage"
                >
                    <Printer class="size-4" />
                    {{ $t('Print') }}
                </Button>
            </div>
        </div>

        <header>
            <h1 class="text-xl font-semibold">{{ event.name }}</h1>
            <p class="text-sm text-text-muted">
                {{ $t('Attendees') }} · {{ rows.length }}
                <template v-if="outsideEventDay">
                    · {{ $t('Last known — no event day today') }}
                </template>
            </p>
        </header>

        <Table class="print:text-xs" data-test="attendees-print-table">
            <TableHeader>
                <TableRow class="hover:bg-surface">
                    <TableHead>{{ $t('Seat') }}</TableHead>
                    <TableHead>{{ $t('Name') }}</TableHead>
                    <TableHead>{{ $t('Username') }}</TableHead>
                    <TableHead>{{ $t('Ticket') }}</TableHead>
                    <TableHead>{{ $t('Check-in') }}</TableHead>
                    <TableHead class="text-center">
                        {{ $t('Present') }}
                    </TableHead>
                </TableRow>
            </TableHeader>
            <TableBody>
                <TableRow
                    v-for="row in rows"
                    :key="row.admissionId"
                    class="break-inside-avoid hover:bg-surface"
                >
                    <TableCell class="font-medium">
                        {{ row.seat ?? '—' }}
                    </TableCell>
                    <TableCell>{{ nameText(row) }}</TableCell>
                    <TableCell>
                        {{ row.holderUsername ? `@${row.holderUsername}` : '' }}
                    </TableCell>
                    <TableCell>
                        {{ row.ticketType }}
                        <span class="text-text-muted"
                            >· {{ row.reference }}</span
                        >
                    </TableCell>
                    <TableCell>{{ checkInText(row) }}</TableCell>
                    <TableCell class="text-center">
                        <span
                            class="inline-block size-4 border-2 border-text align-middle"
                            aria-hidden="true"
                        />
                    </TableCell>
                </TableRow>
            </TableBody>
        </Table>
    </div>
</template>
