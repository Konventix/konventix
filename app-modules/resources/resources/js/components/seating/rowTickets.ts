import { trans, transChoice } from 'laravel-vue-i18n';
import { formatCalendarDate, formatDateTime } from '@/lib/datetime';

/**
 * The words of a row ticket on the organiser's Row tickets tab and the
 * buyer's row card (ADR-0090, design §7.4, D-REG-28): "6 people · 10 seats"
 * and where it stands. Lookups at call time, never module constants: the
 * catalog loads after this module is imported (ADR-0068).
 */
type RowTicket = Konventix.Resources.Data.RowTicketData;

/** "1 row · 6 people · 10 seats", the console's figure (D-REG-28). */
export function rowTicketFigures(people: number, seats: number): string {
    return [
        transChoice('{1} :count person|[0,*] :count people', people, {
            count: String(people),
        }),
        transChoice('{1} :count seat|[0,*] :count seats', seats, {
            count: String(seats),
        }),
    ].join(' · ');
}

/** How many holders picked, of how many tickets. */
export function rowTicketPicks(picked: number, people: number): string {
    return trans(':picked of :people picked a seat', {
        picked: String(picked),
        people: String(people),
    });
}

/**
 * Where the row ticket stands, in words — never colour alone (BFSG). Null
 * for a seated row ticket: nothing is open.
 */
export function rowTicketStatusText(ticket: RowTicket): string | null {
    switch (ticket.status) {
        case 'held':
            return ticket.holdExpiresAt
                ? trans('Held in a checkout until :time', {
                      time: formatDateTime(ticket.holdExpiresAt),
                  })
                : trans('Held in a checkout');
        case 'awaiting_approval':
            return trans('Waiting for approval');
        case 'awaiting_invoice':
            return trans('Waiting for the invoice to be paid');
        case 'awaiting_transfer':
            if (ticket.dueOn === null) {
                return trans('Bank transfer not paid yet');
            }

            return ticket.overdue
                ? trans('Bank transfer overdue since :date', {
                      date: formatCalendarDate(ticket.dueOn),
                  })
                : trans('Bank transfer not paid yet, due :date', {
                      date: formatCalendarDate(ticket.dueOn),
                  });
        case 'awaiting_door_payment':
            return trans('Payment at the entrance not made yet');
        case 'awaiting_confirmation':
            return trans('Waiting for approval or payment');
        case 'awaiting_payment':
            return trans(
                'Paid later: waiting for the bank transfer or the payment at the entrance',
            );
        case 'without_row':
            return trans('No row: move this row ticket to a free row');
        default:
            return null;
    }
}

/** The tickets that sit in the row — the ones a swap can trade. */
export function seatedTickets(
    ticket: RowTicket,
): Konventix.Resources.Data.RowTicketSeatData[] {
    return ticket.tickets.filter((seat) => seat.placeId !== null);
}
