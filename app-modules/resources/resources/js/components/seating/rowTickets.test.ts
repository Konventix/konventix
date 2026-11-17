import { describe, expect, it, vi } from 'vitest';
import {
    rowTicketFigures,
    rowTicketPicks,
    rowTicketStatusText,
    seatedTickets,
} from './rowTickets';

vi.mock('laravel-vue-i18n', () => ({
    trans: (key: string, replacements: Record<string, string> = {}) =>
        Object.entries(replacements).reduce(
            (text, [name, value]) => text.replace(`:${name}`, value),
            key,
        ),
    transChoice: (
        key: string,
        count: number,
        replacements: Record<string, string> = {},
    ) => {
        const [one, many] = key
            .split('|')
            .map((part) => part.replace(/^\{1\} |^\[0,\*\] /, ''));

        return Object.entries(replacements).reduce(
            (text, [name, value]) => text.replace(`:${name}`, value),
            count === 1 ? one : many,
        );
    },
}));

vi.mock('@/lib/datetime', () => ({
    formatDateTime: (value: string) => `at ${value}`,
    formatCalendarDate: (value: string) => `day ${value}`,
}));

type RowTicket = Konventix.Resources.Data.RowTicketData;

function ticket(overrides: Partial<RowTicket> = {}): RowTicket {
    return {
        claimId: 'c1',
        registrationId: 'r1',
        registrationUrl: null,
        buyerName: 'Berta',
        buyerUsername: null,
        seatRowId: 'row-1',
        rowLabel: 'Reihe 3',
        groupName: null,
        groupsOnly: false,
        people: 6,
        seatCount: 10,
        picked: 2,
        status: 'seated',
        holdExpiresAt: null,
        dueOn: null,
        overdue: false,
        tickets: [
            {
                admissionId: 'a1',
                number: 1,
                holderName: 'Anna',
                holderUsername: null,
                placeId: 'p1',
                placeRef: 'A-01',
                bookingId: 'b1',
            },
            {
                admissionId: 'a2',
                number: 2,
                holderName: null,
                holderUsername: null,
                placeId: null,
                placeRef: null,
                bookingId: null,
            },
        ],
        ...overrides,
    };
}

describe('row ticket words (D-REG-28)', () => {
    it('says people and seats, singular and plural', () => {
        expect(rowTicketFigures(6, 10)).toBe('6 people · 10 seats');
        expect(rowTicketFigures(1, 1)).toBe('1 person · 1 seat');
        expect(rowTicketPicks(2, 6)).toBe('2 of 6 picked a seat');
    });

    it('says where a row ticket stands, and nothing for a seated one', () => {
        expect(rowTicketStatusText(ticket())).toBeNull();
        expect(
            rowTicketStatusText(ticket({ status: 'held', holdExpiresAt: 'T' })),
        ).toBe('Held in a checkout until at T');
        expect(
            rowTicketStatusText(ticket({ status: 'awaiting_confirmation' })),
        ).toBe('Waiting for approval or payment');
        expect(
            rowTicketStatusText(ticket({ status: 'awaiting_payment' })),
        ).toContain('bank transfer');
        expect(
            rowTicketStatusText(ticket({ status: 'without_row' })),
        ).toContain('No row');
        expect(
            rowTicketStatusText(ticket({ status: 'awaiting_approval' })),
        ).toBe('Waiting for approval');
        expect(
            rowTicketStatusText(
                ticket({ status: 'awaiting_transfer', dueOn: '2026-11-01' }),
            ),
        ).toBe('Bank transfer not paid yet, due day 2026-11-01');
        expect(
            rowTicketStatusText(
                ticket({
                    status: 'awaiting_transfer',
                    dueOn: '2026-11-01',
                    overdue: true,
                }),
            ),
        ).toBe('Bank transfer overdue since day 2026-11-01');
        expect(
            rowTicketStatusText(ticket({ status: 'awaiting_door_payment' })),
        ).toBe('Payment at the entrance not made yet');
    });

    it('offers only the tickets that sit in the row for a swap', () => {
        expect(seatedTickets(ticket()).map((seat) => seat.admissionId)).toEqual(
            ['a1'],
        );
    });
});
