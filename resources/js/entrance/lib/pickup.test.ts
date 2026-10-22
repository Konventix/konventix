import { describe, expect, it } from 'vitest';
import {
    clampQuantity,
    codeToLookUp,
    handOverLines,
    isCompleteCode,
    isPickupScan,
    lineSummary,
    nextQuantities,
    pickupFailure,
    pickupScanAction,
    refusalSentence,
    requiredAge,
    ticketHint,
    unitsChosen,
} from './pickup';
import type { PickupLine, PickupView } from './pickup';

function line(over: Partial<PickupLine> = {}): PickupLine {
    return {
        orderLineId: 'l1',
        label: 'Club Mate',
        quantity: 6,
        handedOverQuantity: 0,
        creditedQuantity: 0,
        leftQuantity: 6,
        prepared: false,
        minimumAge: null,
        ...over,
    };
}

function view(over: Partial<PickupView> = {}): PickupView {
    return {
        pickupCode: 'ABCD-EFGH',
        orderReference: '7K3M9Q2X',
        buyerName: 'Erika Musterfrau',
        ticketCheckedIn: false,
        lines: [line()],
        open: true,
        minimumAge: null,
        ...over,
    };
}

describe('a pickup QR is told apart from a ticket (ADR-0087 point 6)', () => {
    it('recognises the KVXP1 prefix in any case, after leading whitespace', () => {
        expect(isPickupScan('KVXP1.ABCD-EFGH')).toBe(true);
        expect(isPickupScan('  kvxp1.abcd-efgh')).toBe(true);
        expect(isPickupScan('​KVXP1.ABCD-EFGH')).toBe(true);
    });

    it('never takes a ticket token or a bare code for a pickup scan', () => {
        expect(isPickupScan('KVX1.eyJhbGciOi.signature')).toBe(false);
        expect(isPickupScan('ABCD-EFGH')).toBe(false);
        expect(isPickupScan('')).toBe(false);
    });

    it('opens the pickup mode at a pickup point and refuses the QR anywhere else', () => {
        expect(
            pickupScanAction('KVXP1.ABCD-EFGH', { handsOverPickups: true }),
        ).toBe('open');
        expect(
            pickupScanAction('KVXP1.ABCD-EFGH', { handsOverPickups: false }),
        ).toBe('refuse');
        expect(pickupScanAction('KVX1.token', { handsOverPickups: true })).toBe(
            'not-pickup',
        );
    });

    it('asks the server only about a whole code, however it was typed', () => {
        for (const typed of [
            'ABCD-EFGH',
            'abcdefgh',
            'abcd efgh',
            'KVXP1.ABCD-EFGH',
            'abcd–efgh',
        ]) {
            expect(isCompleteCode(typed)).toBe(true);
        }

        // Too short, too long, a 0/O/1/I/L that no code carries.
        for (const typed of ['ABCD', 'ABCD-EFGHJ', 'ABCD-EFG0', 'IIII-LLLL']) {
            expect(isCompleteCode(typed)).toBe(false);
        }
    });
});

describe('the code field', () => {
    it('takes the last scanned payload when a scanner typed after earlier text', () => {
        expect(codeToLookUp('abcd KVXP1.WXYZ-2345')).toBe('KVXP1.WXYZ-2345');
        expect(codeToLookUp('KVXP1.ABCD-EFGHkvxp1.WXYZ-2345')).toBe(
            'kvxp1.WXYZ-2345',
        );
        expect(codeToLookUp('  abcd-efgh ')).toBe('abcd-efgh');
        expect(codeToLookUp('KVXP1.ABCD-EFGH')).toBe('KVXP1.ABCD-EFGH');
    });
});

describe('choosing units (D-COM-24, D-COM-33)', () => {
    it('holds a quantity between nothing and what is left', () => {
        expect(clampQuantity(3, 6)).toBe(3);
        expect(clampQuantity(9, 6)).toBe(6);
        expect(clampQuantity(-1, 6)).toBe(0);
        expect(clampQuantity('x', 6)).toBe(0);
        expect(clampQuantity(2.7, 6)).toBe(2);
    });

    it('starts at everything left and keeps a choice while the line has not moved', () => {
        const first = nextQuantities({}, [
            line(),
            line({ orderLineId: 'l2', leftQuantity: 0 }),
        ]);

        expect(first).toEqual({
            l1: { left: 6, quantity: 6 },
            l2: { left: 0, quantity: 0 },
        });

        const chosen = { ...first, l1: { left: 6, quantity: 2 } };

        expect(nextQuantities(chosen, [line()]).l1.quantity).toBe(2);
        // Another handover moved the line: start again at what is left.
        expect(
            nextQuantities(chosen, [
                line({ leftQuantity: 4, handedOverQuantity: 2 }),
            ]).l1,
        ).toEqual({ left: 4, quantity: 4 });
        expect(unitsChosen(chosen)).toBe(2);
    });

    it('asks for the highest age among the lines going out now, and none when the restricted line stays', () => {
        const lines = [
            line(),
            line({ orderLineId: 'beer', minimumAge: 16 }),
            line({ orderLineId: 'gin', minimumAge: 18 }),
        ];

        expect(
            requiredAge(lines, {
                l1: { left: 6, quantity: 1 },
                beer: { left: 6, quantity: 2 },
                gin: { left: 6, quantity: 1 },
            }),
        ).toBe(18);
        expect(
            requiredAge(lines, {
                l1: { left: 6, quantity: 1 },
                beer: { left: 6, quantity: 2 },
                gin: { left: 6, quantity: 0 },
            }),
        ).toBe(16);
        expect(
            requiredAge(lines, {
                l1: { left: 6, quantity: 1 },
                beer: { left: 6, quantity: 0 },
                gin: { left: 6, quantity: 0 },
            }),
        ).toBeNull();
    });

    it('sends the chosen units with the handed-over count the device saw, nothing for lines left at zero', () => {
        const lines = [
            line({ handedOverQuantity: 2, leftQuantity: 4 }),
            line({ orderLineId: 'l2' }),
        ];

        expect(
            handOverLines(
                { l1: { left: 4, quantity: 3 }, l2: { left: 6, quantity: 0 } },
                lines,
            ),
        ).toEqual([{ order_line_id: 'l1', quantity: 3, handed_over: 2 }]);
    });
});

describe('what the door says', () => {
    it('sums a line up and names refunds only when there are some', () => {
        expect(
            lineSummary(line({ handedOverQuantity: 2, leftQuantity: 4 })),
        ).toBe('Ordered: 6 · Handed over: 2 · Left: 4');
        expect(
            lineSummary(line({ creditedQuantity: 1, leftQuantity: 5 })),
        ).toBe('Ordered: 6 · Handed over: 0 · Refunded: 1 · Left: 5');
    });

    it('gives the ticket hint as a hint (D-COM-23)', () => {
        expect(ticketHint(view())).toBe(
            'Erika Musterfrau holds the ticket and is not checked in yet.',
        );
        expect(
            ticketHint(view({ ticketCheckedIn: true, buyerName: null })),
        ).toBe('The ticket holder holds the ticket and is checked in.');
        expect(ticketHint(view({ ticketCheckedIn: null }))).toBe(
            'No ticket is tied to this order.',
        );
    });

    it('turns every refusal code into its own sentence and falls back to the server only for an unknown one', () => {
        expect(refusalSentence('changed', 'x')).toContain(
            'changed in the meantime',
        );
        expect(refusalSentence('age_not_confirmed', 'x')).toContain('age');
        expect(refusalSentence('too_many', 'x')).toContain('More units');
        expect(refusalSentence(null, 'Server words')).toBe('Server words');
        expect(refusalSentence(null, null)).toBe('Nothing was handed over.');
    });

    it('says what a failed request means', () => {
        expect(pickupFailure(404)).toContain('No paid pickup order');
        expect(pickupFailure(403)).toContain('not at a pickup point');
        expect(pickupFailure(429)).toContain('Wait a moment');
        expect(pickupFailure(null)).toContain('connection');
    });
});
