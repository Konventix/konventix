import { describe, expect, it } from 'vitest';
import { barShare, figuresText, statusText, statusTone } from './ticketStats';

type Row = Konventix.Registration.Data.TicketStatsRowData;

function row(overrides: Partial<Row> = {}): Row {
    return {
        name: null,
        state: 'on-sale',
        salesStart: null,
        sold: 25,
        total: 100,
        available: 75,
        ...overrides,
    };
}

describe('barShare', () => {
    it('fills the bar with the sold share of the total', () => {
        expect(barShare(row())).toBe(25);
        expect(barShare(row({ sold: 1, total: 3 }))).toBe(33);
    });

    it('keeps the bar within its track', () => {
        expect(barShare(row({ sold: 120, total: 100 }))).toBe(100);
        expect(barShare(row({ sold: -2, total: 100 }))).toBe(0);
    });

    it('is full where the ceiling admits nothing', () => {
        expect(barShare(row({ sold: 0, total: 0 }))).toBe(100);
    });

    it('draws no bar without numbers, without a ceiling or before the sale', () => {
        expect(
            barShare(row({ sold: null, total: null, available: null })),
        ).toBeNull();
        expect(barShare(row({ total: null, available: null }))).toBeNull();
        expect(barShare(row({ state: 'before-sale' }))).toBeNull();
    });
});

describe('statusText', () => {
    it('counts the remaining places out with exact numbers', () => {
        expect(statusText(row(), 'numbers')).toBe('75 available');
        expect(
            statusText(row({ state: 'few-left', available: 3 }), 'numbers'),
        ).toBe('Only 3 left');
    });

    it('uses a few words in place of the numbers when reduced to the status', () => {
        const hidden = { sold: null, total: null, available: null };

        expect(statusText(row(hidden), 'status')).toBe('Available');
        expect(
            statusText(row({ ...hidden, state: 'few-left' }), 'status'),
        ).toBe('Only a few left');
    });

    it('does not count a group without a ceiling', () => {
        expect(
            statusText(row({ total: null, available: null }), 'numbers'),
        ).toBe('Available');
    });

    it('says sold out and sale ended whatever the display', () => {
        expect(
            statusText(row({ state: 'sold-out', available: 0 }), 'numbers'),
        ).toBe('Sold out');
        expect(
            statusText(row({ state: 'sold-out', available: null }), 'status'),
        ).toBe('Sold out');
        expect(statusText(row({ state: 'after-sale' }), 'numbers')).toBe(
            'Sale ended',
        );
    });

    it('says currently in carts, not sold out, when only open carts fill the sale', () => {
        expect(
            statusText(row({ state: 'in-carts', available: 0 }), 'numbers'),
        ).toBe('Currently in carts');
        expect(
            statusText(row({ state: 'in-carts', available: null }), 'status'),
        ).toBe('Currently in carts');
    });

    it('names the start of a sale that has not begun', () => {
        const text = statusText(
            row({
                state: 'before-sale',
                salesStart: '2026-11-01T10:00:00+01:00',
            }),
            'status',
        );

        expect(text).toContain('Sale starts on');
        expect(text).toContain('2026');
        expect(statusText(row({ state: 'before-sale' }), 'status')).toBe(
            'Not on sale',
        );
    });
});

describe('figuresText', () => {
    it('prints sold against the total, or sold alone without a ceiling', () => {
        expect(figuresText(row())).toBe('25 of 100 sold');
        expect(figuresText(row({ total: null }))).toBe('25 sold');
    });

    it('prints nothing without numbers or before the sale', () => {
        expect(figuresText(row({ sold: null, total: null }))).toBeNull();
        expect(figuresText(row({ state: 'before-sale' }))).toBeNull();
    });

    it('prints no "N of N sold" beside currently in carts, and draws no bar', () => {
        expect(
            figuresText(row({ state: 'in-carts', sold: 100, total: 100 })),
        ).toBeNull();
        expect(
            barShare(row({ state: 'in-carts', sold: 100, total: 100 })),
        ).toBeNull();
    });
});

describe('statusTone', () => {
    it('maps every state to a colour family', () => {
        expect(statusTone('on-sale')).toBe('success');
        expect(statusTone('few-left')).toBe('warning');
        expect(statusTone('sold-out')).toBe('danger');
        expect(statusTone('in-carts')).toBe('warning');
        expect(statusTone('before-sale')).toBe('neutral');
        expect(statusTone('after-sale')).toBe('neutral');
    });
});
