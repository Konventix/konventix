import { describe, expect, it } from 'vitest';
import type { DraftElement, PlanDocument } from './document';
import { newElement } from './document';
import { compareRowPlaces, rowMembers, rowPositions } from './rowOrder';

/**
 * The client mirror of `Plans\SeatRowProjector::compare()` (ADR-0090, design
 * §4.2): the position the editor shows is the one the save will store, so
 * these samples are the PHP test's (`SeatRowProjectionTest`) one for one.
 */
function place(id: string, overrides: Partial<DraftElement> = {}) {
    return newElement('place', id, {
        resourceTypeId: 'cat',
        seatRowId: 'row',
        ...overrides,
    });
}

function documentOf(...elements: DraftElement[]): PlanDocument {
    return {
        schema: 'konventix.plan/v1',
        elements,
        seatRows: [{ id: 'row', label: 'Row 1', groupsOnly: false }],
    } as PlanDocument;
}

function order(...elements: DraftElement[]): string[] {
    return rowMembers(documentOf(...elements), 'row').map(
        (element) => element.ref ?? element.label ?? element.id,
    );
}

describe('compareRowPlaces', () => {
    it('puts A-2 before A-10: the trailing run is a number', () => {
        expect(
            order(
                place('a', { ref: 'A-10' }),
                place('b', { ref: 'A-2' }),
                place('c', { ref: 'A-1' }),
            ),
        ).toEqual(['A-1', 'A-2', 'A-10']);
    });

    it('sorts by the text before the run first, then the run, a missing run first', () => {
        expect(
            order(
                place('1', { ref: 'Z-3' }),
                place('2', { ref: 'Z-03' }),
                place('3', { ref: 'Z' }),
                place('4', { ref: 'Y-9' }),
                place('5', { ref: null, label: 'Y-10' }),
            ),
        ).toEqual(['Y-9', 'Y-10', 'Z', 'Z-03', 'Z-3']);
    });

    it('falls back from the ref to the label to the id', () => {
        expect(
            order(
                place('p-b', { ref: null, label: null }),
                place('p-a', { ref: null, label: null }),
                place('x', { ref: 'p-0', label: 'zzz' }),
            ),
        ).toEqual(['p-0', 'p-a', 'p-b']);
    });

    it('compares runs of any length as numbers, never as machine integers', () => {
        const small = place('s', { ref: 'S-99999999999999999999' });
        const big = place('b', { ref: 'S-100000000000000000000' });

        expect(compareRowPlaces(small, big)).toBeLessThan(0);
        expect(compareRowPlaces(big, small)).toBeGreaterThan(0);
    });

    it('breaks a complete tie by id', () => {
        const a = place('a', { ref: 'A-1' });
        const b = place('b', { ref: 'A-1' });

        expect(compareRowPlaces(a, b)).toBeLessThan(0);
        expect(compareRowPlaces(a, a)).toBe(0);
    });
});

describe('rowPositions', () => {
    it('gives each member its 1-based position and the row size', () => {
        const positions = rowPositions(
            documentOf(
                place('a', { ref: 'A-2' }),
                place('b', { ref: 'A-1' }),
                place('c', { ref: 'B-1', seatRowId: null }),
            ),
        );

        expect(positions.get('b')).toEqual({
            rowId: 'row',
            position: 1,
            count: 2,
        });
        expect(positions.get('a')).toEqual({
            rowId: 'row',
            position: 2,
            count: 2,
        });
        expect(positions.has('c')).toBe(false);
    });

    it('ignores a name that is no row of the document, like the projection', () => {
        const positions = rowPositions(
            documentOf(
                place('a', { ref: 'A-1' }),
                place('b', { ref: 'A-2', seatRowId: 'ghost' }),
            ),
        );

        expect([...positions.keys()]).toEqual(['a']);
    });
});
