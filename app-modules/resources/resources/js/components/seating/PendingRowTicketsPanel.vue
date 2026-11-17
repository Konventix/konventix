<script setup lang="ts">
import type { ColumnDef } from '@tanstack/vue-table';
import { trans } from 'laravel-vue-i18n';
import { DataTable, col } from '@/components/admin/data-table';
import { formatCalendarDate } from '@/lib/datetime';
import { personLabel } from '@/lib/personLabel';

/**
 * The organiser's list of open row tickets (#614, D-RES-10, R8): rows that are
 * held, without a clock, for a registration that still waits for an
 * organiser's approval, an unpaid bank transfer or invoice (the transfer's due
 * day, marked overdue once it has passed) or a payment at the entrance — the
 * row, its seats, the group, the buyer and since when. The links open the
 * registration (with `registration.view-registrations`) and the manual
 * cancellation list the reason belongs to: the orders awaiting settlement for
 * a transfer, the event's door desk for the entrance. **Nothing is cancelled
 * automatically and nothing here cancels** (ADR-0071 point 7): an operator
 * cancels the unpaid order by hand there, which frees every seat and the quota.
 * A row leaves the list when the money is booked, the application decided or
 * the registration cancelled.
 */
type Pending = Konventix.Resources.Data.PendingRowTicketData;

const props = defineProps<{ tickets: Pending[] }>();

function reasonLabel(ticket: Pending): string {
    switch (ticket.awaiting) {
        case 'approval':
            return trans('Approval');
        case 'bank_transfer':
            return trans('Bank transfer');
        case 'on_site':
            return trans('Payment at the entrance');
        case 'invoice':
            return trans('Invoice');
    }
}

/** The link's words; nothing for a reason that has no list or a viewer who may not open it. */
function listLabel(ticket: Pending): string {
    if (ticket.listUrl === null) {
        return '';
    }

    return ticket.awaiting === 'on_site'
        ? trans('Open the door desk')
        : trans('Open unpaid bank transfers');
}

const columns: ColumnDef<Pending>[] = [
    col.primary<Pending>('rowLabel', {
        label: trans('Row'),
        href: (ticket) => ticket.registrationUrl,
        text: (ticket) => ticket.rowLabel ?? '—',
    }),
    col.number<Pending>('seats', { label: trans('Seats') }),
    col.text<Pending>('groupName', { label: trans('Group'), muted: true }),
    col.text<Pending>('buyerName', {
        label: trans('Buyer'),
        muted: true,
        text: (ticket) =>
            personLabel(ticket.buyerName, ticket.buyerUsername) || '—',
    }),
    col.badge<Pending>('awaiting', {
        label: trans('Waiting for'),
        variant: () => 'outline',
        text: reasonLabel,
    }),
    col.custom<Pending>('due', {
        label: trans('Due'),
        cell: (ticket) =>
            ticket.dueOn === null
                ? '—'
                : ticket.overdue
                  ? `${formatCalendarDate(ticket.dueOn)} · ${trans('Overdue')}`
                  : formatCalendarDate(ticket.dueOn),
    }),
    col.date<Pending>('since', { label: trans('Since'), style: 'date' }),
    col.link<Pending>('listUrl', {
        label: trans('Cancel by hand'),
        href: (ticket) => ticket.listUrl,
        text: listLabel,
    }),
];
</script>

<template>
    <div class="flex flex-col gap-3" data-test="pending-row-tickets">
        <p class="max-w-prose text-sm text-text-muted">
            {{
                $t(
                    'Rows held for a registration that still waits for an approval or a payment. Nothing is cancelled automatically: an unpaid order is cancelled by hand from the list the link opens, which frees every seat of the row.',
                )
            }}
        </p>

        <DataTable
            data-test="pending-row-tickets-table"
            :columns="columns"
            :data="props.tickets"
            :get-row-id="(ticket: Pending) => ticket.claimId"
            :empty="{
                message: $t(
                    'No row ticket is waiting for an approval or a payment.',
                ),
            }"
        />
    </div>
</template>
