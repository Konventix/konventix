import { describe, expect, it } from 'vitest';
import {
    selectionChips,
    selectionDeviation,
    selectionFilterDef,
} from './selectionFilters';

describe('selectionDeviation', () => {
    it('is none when the list shows the selection', () => {
        expect(selectionDeviation('b1', 'b1')).toBe('none');
        expect(selectionDeviation(null, null)).toBe('none');
        expect(selectionDeviation(null, undefined)).toBe('none');
    });
    it('is all when the list cleared a selection', () => {
        expect(selectionDeviation(null, 'b1')).toBe('all');
    });
    it('is other when the list picked something else', () => {
        expect(selectionDeviation('b2', 'b1')).toBe('other');
        expect(selectionDeviation('b2', null)).toBe('other');
    });
});

describe('selectionFilterDef', () => {
    it('clears with all, so a cleared list stays cleared', () => {
        expect(
            selectionFilterDef('brand', 'Brands', null, [
                { id: 'b1', name: 'SXLAN' },
            ]),
        ).toEqual({
            name: 'brand',
            label: 'Brands',
            value: null,
            options: [{ value: 'b1', label: 'SXLAN' }],
            clearValue: 'all',
        });
    });
});

describe('selectionChips', () => {
    const names = {
        brandName: (id: string | null) => (id === null ? 'All' : `B:${id}`),
        eventName: (id: string | null) => (id === null ? 'All' : `E:${id}`),
    };

    it('shows one chip per deviating filter', () => {
        expect(
            selectionChips({
                filters: { brand: null, event: null },
                selection: { brandId: 'b1', eventId: 'e1' },
                hasEvent: true,
                ...names,
            }),
        ).toEqual([
            {
                name: 'brand',
                deviation: 'all',
                currentLabel: 'All',
                selectedLabel: 'B:b1',
            },
            {
                name: 'event',
                deviation: 'all',
                currentLabel: 'All',
                selectedLabel: 'E:e1',
            },
        ]);
    });

    it('ignores the event filter on a brand-only list', () => {
        expect(
            selectionChips({
                filters: { brand: 'b1' },
                selection: { brandId: 'b1', eventId: 'e1' },
                hasEvent: false,
                ...names,
            }),
        ).toEqual([]);
    });

    it('shows nothing without a selection', () => {
        expect(
            selectionChips({
                filters: { brand: 'b2', event: null },
                selection: null,
                hasEvent: true,
                ...names,
            }),
        ).toEqual([]);
    });

    it('reports a different pick as other', () => {
        expect(
            selectionChips({
                filters: { brand: 'b2' },
                selection: { brandId: 'b1', eventId: null },
                hasEvent: false,
                ...names,
            }),
        ).toEqual([
            {
                name: 'brand',
                deviation: 'other',
                currentLabel: 'B:b2',
                selectedLabel: 'B:b1',
            },
        ]);
    });
});
