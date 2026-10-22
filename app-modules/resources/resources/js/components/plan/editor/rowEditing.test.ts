import { describe, expect, it } from 'vitest';
import type { DraftDocument, DraftElement, PlanDocument } from './document';
import { clone, newElement } from './document';
import {
    assignToRow,
    dissolveRow,
    formRow,
    nextRowLabel,
    placesOf,
    pruneEmptyRows,
    selectedRowId,
} from './rowEditing';

/**
 * Rows as edits (ADR-0090, D-RES-09): a row is an entry of `seatRows`, its
 * members are the places that name it, so forming, moving and dissolving are
 * one field on each place.
 */
function place(id: string, overrides: Partial<DraftElement> = {}) {
    return newElement('place', id, {
        resourceTypeId: 'cat',
        ref: id,
        ...overrides,
    });
}

function documentOf(
    elements: DraftElement[],
    seatRows: PlanDocument['seatRows'] = [],
): DraftDocument {
    return clone({
        schema: 'konventix.plan/v1',
        elements,
        seatRows,
    }) as DraftDocument;
}

describe('formRow', () => {
    it('adds the row and points the given places at it', () => {
        const draft = documentOf([place('a'), place('b'), place('c')]);

        formRow(draft, ['a', 'b'], 'r1', 'Row 1');

        expect(draft.seatRows).toEqual([
            { id: 'r1', label: 'Row 1', groupsOnly: false },
        ]);
        expect(draft.elements.map((element) => element.seatRowId)).toEqual([
            'r1',
            'r1',
            null,
        ]);
    });

    it('takes a place out of its old row: one field, one row', () => {
        const draft = documentOf(
            [
                place('a', { seatRowId: 'old' }),
                place('b', { seatRowId: 'old' }),
                place('c', { seatRowId: 'old' }),
            ],
            [{ id: 'old', label: 'Row 1', groupsOnly: false }],
        );

        formRow(draft, ['b', 'c'], 'r2', 'Row 2');

        expect(draft.elements.map((element) => element.seatRowId)).toEqual([
            'old',
            'r2',
            'r2',
        ]);
    });

    it('leaves anything but a place alone', () => {
        const draft = documentOf([
            newElement('zone', 'z'),
            place('a'),
            place('b'),
        ]);

        formRow(draft, ['z', 'a', 'b'], 'r1', 'Row 1');

        expect(draft.elements[0].seatRowId).toBeNull();
    });
});

describe('assignToRow and dissolveRow', () => {
    it('moves places into a row, or out of every row', () => {
        const draft = documentOf(
            [place('a'), place('b', { seatRowId: 'r1' })],
            [{ id: 'r1', label: 'Row 1', groupsOnly: false }],
        );

        assignToRow(draft, ['a'], 'r1');
        expect(draft.elements.map((element) => element.seatRowId)).toEqual([
            'r1',
            'r1',
        ]);

        assignToRow(draft, ['a', 'b'], null);
        expect(draft.elements.map((element) => element.seatRowId)).toEqual([
            null,
            null,
        ]);
    });

    it('removes the entry and frees its places, keeping the other rows', () => {
        const draft = documentOf(
            [
                place('a', { seatRowId: 'r1' }),
                place('b', { seatRowId: 'r1' }),
                place('c', { seatRowId: 'r2' }),
                place('d', { seatRowId: 'r2' }),
            ],
            [
                { id: 'r1', label: 'Row 1', groupsOnly: false },
                { id: 'r2', label: 'Row 2', groupsOnly: true },
            ],
        );

        dissolveRow(draft, 'r1');

        expect(draft.seatRows.map((row) => row.id)).toEqual(['r2']);
        expect(draft.elements.map((element) => element.seatRowId)).toEqual([
            null,
            null,
            'r2',
            'r2',
        ]);
    });
});

describe('pruneEmptyRows', () => {
    it('drops a row no place names, keeps the others', () => {
        const draft = documentOf(
            [place('a', { seatRowId: 'r1' })],
            [
                { id: 'r1', label: 'Row 1', groupsOnly: false },
                { id: 'r2', label: 'Row 2', groupsOnly: false },
            ],
        );

        pruneEmptyRows(draft);

        expect(draft.seatRows.map((row) => row.id)).toEqual(['r1']);
    });
});

describe('nextRowLabel', () => {
    it('proposes the first number no row carries, ignoring case', () => {
        const document = documentOf(
            [],
            [
                { id: 'r1', label: 'Row 1', groupsOnly: false },
                { id: 'r3', label: ' row 2 ', groupsOnly: false },
            ],
        );

        expect(nextRowLabel(document)).toBe('Row 3');
        expect(nextRowLabel(documentOf([]))).toBe('Row 1');
    });
});

describe('selectedRowId', () => {
    const document = documentOf(
        [
            place('a', { seatRowId: 'r1' }),
            place('b', { seatRowId: 'r1' }),
            place('c', { seatRowId: 'r2' }),
        ],
        [
            { id: 'r1', label: 'Row 1', groupsOnly: false },
            { id: 'r2', label: 'Row 2', groupsOnly: false },
        ],
    );

    it('is the row whose places are exactly the selection', () => {
        expect(selectedRowId(document, ['b', 'a'])).toBe('r1');
    });

    it('is nothing for part of a row, for more than a row, and for a lone place', () => {
        expect(selectedRowId(document, ['a', 'c'])).toBeNull();
        expect(selectedRowId(document, ['a', 'b', 'c'])).toBeNull();
        expect(selectedRowId(document, ['c'])).toBeNull();
        expect(selectedRowId(document, [])).toBeNull();
    });
});

describe('placesOf', () => {
    it('keeps the places among the elements', () => {
        const kept = placesOf([newElement('zone', 'z'), place('a')]);

        expect(kept.map((element) => element.id)).toEqual(['a']);
    });
});
