import type { ColumnDef } from '@tanstack/vue-table';
import { trans } from 'laravel-vue-i18n';
import { h } from 'vue';
import { col } from '@/components/admin/data-table';
import type { BadgeVariants } from '@/components/ui/badge';
import { TableLink } from '@/components/ui/table';
import { show as showRegistration } from '@/routes/admin/registrations';
import { show as showTicket } from '@/routes/admin/tickets';
import { edit as editUser } from '@/routes/admin/users';
import { admissionStateLabel, registrationStatusLabel } from '../../lib/labels';
import AttendeeCheckInCell from './AttendeeCheckInCell.vue';

export type AttendeeRow = Konventix.Admission.Data.AttendeeRowData;

/** The list row: the ticket plus the text its primary column shows. */
export type AttendeeListRow = AttendeeRow & { name: string };

/**
 * The holder's name, or the "Unassigned" label for a ticket nobody holds yet
 * (attendee-list design §4.1, D-ATT-05).
 */
export function attendeeListRows(rows: AttendeeRow[]): AttendeeListRow[] {
    return rows.map((row) => ({
        ...row,
        name:
            row.holderUserId !== null
                ? (row.holderName ?? trans('Unnamed holder'))
                : trans('Unassigned'),
    }));
}

const stateVariants: Record<string, BadgeVariants['variant']> = {
    issued: 'outline',
    assigned: 'secondary',
    revoked: 'destructive',
    expired: 'outline',
};

/** The sub line under the holder: `@username`, or who bought an unassigned ticket. */
function holderSub(row: AttendeeListRow): string | null {
    if (row.holderUserId !== null) {
        return row.holderUsername ? `@${row.holderUsername}` : null;
    }

    return `${trans('No holder')} · ${
        row.buyerUserId !== null
            ? `${trans('bought by')} ${row.buyerName ?? trans('an unnamed buyer')}`
            : trans('no buyer on record')
    }`;
}

/** The registration cell: the short id, plus its status when it is not confirmed. */
function registrationText(row: AttendeeListRow): string {
    if (row.registrationId === null) {
        return trans('No registration (crew)');
    }

    const value = row.registrationStatus;
    const status =
        value === null || value === 'confirmed'
            ? null
            : registrationStatusLabel(value);

    return [row.registrationShortId, status].filter(Boolean).join(' · ');
}

/**
 * The attendee list's columns (attendee-list design §4.1). The sortable
 * ids, `name`, `seat` and `activity`, must stay in sync with
 * `AttendeeListQuery::SORTS`.
 *
 * A function, not a constant: the headers are looked up in the catalog,
 * which is loaded after this module is imported (ADR-0068).
 */
export function attendeeColumns(handlers: {
    onCheckIn: (row: AttendeeListRow) => void;
    onCheckOut: (row: AttendeeListRow) => void;
    /** The door's check-in page lists one search result set and cannot sort. */
    sortable?: boolean;
    /**
     * Only the door's check-in page has a panel next to the list that can
     * show where a guest sits (F3c, a slot other modules fill); the attendee
     * list offers no such action.
     */
    onShowSeat?: (row: AttendeeListRow) => void;
    /**
     * The attendee list's "Reprint label" (#655): given only when the viewer
     * may print badges and the event has a usable label station. Offered for
     * a ticket that is still valid.
     */
    onReprintLabel?: (row: AttendeeListRow) => void;
}): ColumnDef<AttendeeListRow>[] {
    const sortable = handlers.sortable ?? true;

    return [
        col.primary<AttendeeListRow>('name', {
            label: trans('Holder'),
            sortable,
            href: (row) =>
                row.holderUserId !== null ? editUser(row.holderUserId) : null,
            sub: holderSub,
        }),
        col.text<AttendeeListRow>('email', {
            label: trans('Email'),
            muted: true,
            priority: 'low',
        }),
        col.text<AttendeeListRow>('ticketType', {
            label: trans('Ticket type'),
        }),
        // The place the ticket sits on, else the registration's unbound
        // places (#103); sorts naturally on the server, unseated last.
        col.custom<AttendeeListRow>('seat', {
            label: trans('Seat'),
            sortable,
            cell: (row) =>
                h(
                    'span',
                    { class: row.seat === null ? 'text-text-muted' : '' },
                    [
                        row.seat ?? '—',
                        row.seatCategory !== null
                            ? h(
                                  'span',
                                  { class: 'block text-xs text-text-muted' },
                                  row.seatCategory,
                              )
                            : null,
                    ],
                ),
        }),
        // The reference a guest reads out at the desk (design §3), as a
        // real link to the ticket page (D-ATT-05).
        col.link<AttendeeListRow>('reference', {
            label: trans('Ticket'),
            href: (row) => showTicket(row.admissionId),
        }),
        col.custom<AttendeeListRow>('registrationShortId', {
            label: trans('Registration'),
            priority: 'low',
            cell: (row) =>
                h(
                    TableLink,
                    {
                        href:
                            row.registrationId !== null
                                ? showRegistration(row.registrationId)
                                : null,
                        ...(row.registrationId !== null
                            ? {
                                  'aria-label': trans('Registration :id', {
                                      id: row.registrationShortId ?? '',
                                  }),
                              }
                            : {}),
                    },
                    () => registrationText(row),
                ),
        }),
        col.badge<AttendeeListRow>('state', {
            label: trans('State'),
            variant: (row) => stateVariants[row.state] ?? 'outline',
            text: (row) => admissionStateLabel(row.state),
        }),
        col.custom<AttendeeListRow>('activity', {
            label: trans('Check-in'),
            sortable,
            cell: (row) => h(AttendeeCheckInCell, { checkIn: row.checkIn }),
        }),
        // Check in, Check out, Show ticket (design §4.3, D-ATT-03): the two
        // writes open their dialogs and only appear when the row allows them
        // (the server decides regardless).
        col.actions<AttendeeListRow>(
            (row) => [
                ...(row.canCheckIn
                    ? [
                          {
                              label: trans('Check in'),
                              inline: true,
                              onSelect: () => handlers.onCheckIn(row),
                          },
                      ]
                    : []),
                ...(row.canCheckOut
                    ? [
                          {
                              label: trans('Check out'),
                              inline: true,
                              onSelect: () => handlers.onCheckOut(row),
                          },
                      ]
                    : []),
                ...(handlers.onShowSeat !== undefined
                    ? [
                          {
                              label: trans('Show seat on the plan'),
                              onSelect: () => handlers.onShowSeat?.(row),
                          },
                      ]
                    : []),
                ...(handlers.onReprintLabel !== undefined &&
                ['issued', 'assigned'].includes(row.state)
                    ? [
                          {
                              label: trans('Reprint label'),
                              onSelect: () => handlers.onReprintLabel?.(row),
                          },
                      ]
                    : []),
                {
                    label: trans('Show ticket'),
                    href: showTicket(row.admissionId),
                },
                ...(row.buyerUserId !== null
                    ? [
                          {
                              label: trans('Open buyer'),
                              href: editUser(row.buyerUserId),
                          },
                      ]
                    : []),
            ],
            {
                label: (row) =>
                    trans('More actions for :name', { name: row.name }),
            },
        ),
    ];
}
