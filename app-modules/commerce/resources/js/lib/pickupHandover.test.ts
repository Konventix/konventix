import { describe, expect, it } from 'vitest';
import {
    clampQuantity,
    consoleQuery,
    handOverLines,
    nextQuantities,
    requiredAge,
    unitsChosen,
    unpackedLines,
} from './pickupHandover';
import type { PickupLine, Quantities } from './pickupHandover';

function line(overrides: Partial<PickupLine> = {}): PickupLine {
    return {
        orderLineId: 'l1',
        label: 'Club Mate',
        quantity: 6,
        handedOverQuantity: 0,
        creditedQuantity: 0,
        leftQuantity: 6,
        status: 'paid',
        minimumAge: null,
        preparedAt: null,
        handedOverAt: null,
        ...overrides,
    };
}

describe('clampQuantity', () => {
    it('keeps a whole number inside 0..left', () => {
        expect(clampQuantity(3, 6)).toBe(3);
        expect(clampQuantity('4', 6)).toBe(4);
        expect(clampQuantity(9, 6)).toBe(6);
        expect(clampQuantity(-2, 6)).toBe(0);
    });

    it('turns the unusable into 0 and cuts a fraction', () => {
        expect(clampQuantity('', 6)).toBe(0);
        expect(clampQuantity('abc', 6)).toBe(0);
        expect(clampQuantity(Number.NaN, 6)).toBe(0);
        expect(clampQuantity(2.9, 6)).toBe(2);
        expect(clampQuantity(3, 0)).toBe(0);
    });
});

describe('nextQuantities', () => {
    it('starts every line at everything that is left', () => {
        const next = nextQuantities({}, [
            line({ orderLineId: 'a', leftQuantity: 4 }),
            line({ orderLineId: 'b', leftQuantity: 0, status: 'handed_over' }),
        ]);

        expect(next).toEqual({
            a: { left: 4, quantity: 4 },
            b: { left: 0, quantity: 0 },
        });
    });

    it('keeps what was typed while the line is unchanged, and starts over when its left changed', () => {
        const previous: Quantities = {
            a: { left: 4, quantity: 1 },
            b: { left: 6, quantity: 2 },
        };

        const next = nextQuantities(previous, [
            line({ orderLineId: 'a', leftQuantity: 4 }),
            line({ orderLineId: 'b', leftQuantity: 3 }),
        ]);

        expect(next.a).toEqual({ left: 4, quantity: 1 });
        expect(next.b).toEqual({ left: 3, quantity: 3 });
    });

    it('drops a line that is no longer on the order', () => {
        expect(
            Object.keys(
                nextQuantities({ gone: { left: 1, quantity: 1 } }, [
                    line({ orderLineId: 'a' }),
                ]),
            ),
        ).toEqual(['a']);
    });
});

describe('what is handed over', () => {
    it('sends the lines with units only', () => {
        const quantities: Quantities = {
            a: { left: 4, quantity: 2 },
            b: { left: 3, quantity: 0 },
        };

        expect(handOverLines(quantities)).toEqual([
            { orderLineId: 'a', quantity: 2 },
        ]);
        expect(unitsChosen(quantities)).toBe(2);
        expect(unitsChosen({})).toBe(0);
    });
});

describe('requiredAge (D-COM-33)', () => {
    const lines = [
        line({ orderLineId: 'beer', minimumAge: 16 }),
        line({ orderLineId: 'spirit', minimumAge: 18 }),
        line({ orderLineId: 'water', minimumAge: null }),
    ];

    it('is the highest mark among the lines handed over now', () => {
        expect(
            requiredAge(lines, {
                beer: { left: 6, quantity: 6 },
                spirit: { left: 6, quantity: 1 },
                water: { left: 6, quantity: 6 },
            }),
        ).toBe(18);
        expect(
            requiredAge(lines, {
                beer: { left: 6, quantity: 6 },
                spirit: { left: 6, quantity: 0 },
                water: { left: 6, quantity: 6 },
            }),
        ).toBe(16);
    });

    it('asks nothing for unrestricted goods or for a restricted line left at 0', () => {
        expect(
            requiredAge(lines, {
                beer: { left: 6, quantity: 0 },
                spirit: { left: 6, quantity: 0 },
                water: { left: 6, quantity: 3 },
            }),
        ).toBeNull();
        expect(requiredAge(lines, {})).toBeNull();
    });
});

describe('unpackedLines', () => {
    it('lists the paid lines that still have units left', () => {
        const lines = [
            line({ orderLineId: 'paid' }),
            line({ orderLineId: 'packed', status: 'prepared' }),
            line({
                orderLineId: 'credited',
                status: 'paid',
                leftQuantity: 0,
                creditedQuantity: 6,
            }),
            line({
                orderLineId: 'gone',
                status: 'handed_over',
                leftQuantity: 0,
            }),
        ];

        expect(unpackedLines(lines).map((l) => l.orderLineId)).toEqual([
            'paid',
        ]);
    });
});

describe('consoleQuery', () => {
    it('leaves the defaults out', () => {
        expect(consoleQuery({ status: 'open', search: null })).toEqual({});
        expect(
            consoleQuery({ status: 'open', search: '  ', limit: 50 }),
        ).toEqual({});
    });

    it('carries the filter, the search, the open order and a raised limit', () => {
        expect(
            consoleQuery({
                status: 'prepared',
                search: ' ab12 ',
                order: 'o1',
                limit: 100,
            }),
        ).toEqual({
            status: 'prepared',
            search: 'ab12',
            order: 'o1',
            limit: 100,
        });
    });
});
