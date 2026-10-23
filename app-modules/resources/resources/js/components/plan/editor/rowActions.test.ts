import { describe, expect, it } from 'vitest';
import type { PlanDocument } from './document';
import { newElement } from './document';
import { usePlanEditorActions } from './usePlanEditorActions';
import { createPlanStore } from './usePlanStore';

/**
 * The editor's row actions (ADR-0090, D-RES-09): "Form row" from the
 * selected places, "Dissolve row", moving places between rows, revealing a
 * row from the checks — each one labelled mutation, so one undo step — and
 * the store's pruning of a row that lost its last place.
 */
function place(id: string, ref: string, seatRowId: string | null = null) {
    return newElement('place', id, {
        ref,
        resourceTypeId: 'cat',
        seatRowId,
    });
}

function setup(
    seatRows: PlanDocument['seatRows'] = [],
    ...extra: ReturnType<typeof place>[]
) {
    const store = createPlanStore({
        schema: 'konventix.plan/v1',
        elements: [
            place('a', 'A-1'),
            place('b', 'A-2'),
            place('c', 'A-3'),
            newElement('zone', 'z'),
            ...extra,
        ],
        seatRows,
    } as PlanDocument);
    const actions = usePlanEditorActions(store, [], () => undefined);

    return { store, actions };
}

describe('Form row', () => {
    it('forms a row from the selected places with the next free label, in one undo step', () => {
        const { store, actions } = setup();

        store.select(['a', 'b', 'z']);
        actions.formRowFromSelection();

        const [row] = store.document.value.seatRows;

        expect(store.document.value.seatRows).toHaveLength(1);
        expect(row.label).toBe('Row 1');
        expect(row.groupsOnly).toBe(false);
        expect(
            store.document.value.elements.map((element) => element.seatRowId),
        ).toEqual([row.id, row.id, null, null]);
        expect(store.isDirty.value).toBe(true);

        store.undo();

        expect(store.document.value.seatRows).toEqual([]);
        expect(store.isDirty.value).toBe(false);
    });

    it('does nothing for fewer than two selected places', () => {
        const { store, actions } = setup();

        store.select(['a', 'z']);
        actions.formRowFromSelection();

        expect(store.document.value.seatRows).toEqual([]);
        expect(store.canUndo.value).toBe(false);
    });

    it('moves places out of their old row, and a row left with none is gone', () => {
        const { store, actions } = setup([
            { id: 'old', label: 'Row 1', groupsOnly: false },
        ]);
        store.applyMutation('seed', (draft) => {
            draft.elements[0].seatRowId = 'old';
            draft.elements[1].seatRowId = 'old';
        });

        store.select(['a', 'b']);
        actions.formRowFromSelection();

        expect(
            store.document.value.seatRows.map((row) => row.id),
        ).not.toContain('old');
        expect(store.document.value.seatRows).toHaveLength(1);
        // "Row 1" is free again once the old row is gone, but the new row is
        // named while the old one still stands, so it takes the next number.
        expect(store.document.value.seatRows[0].label).toBe('Row 2');
    });
});

describe('Dissolve row', () => {
    it('frees the places of the rows the selected places are in', () => {
        const { store, actions } = setup([
            { id: 'r1', label: 'Row 1', groupsOnly: true },
        ]);
        store.applyMutation('seed', (draft) => {
            draft.elements[0].seatRowId = 'r1';
            draft.elements[1].seatRowId = 'r1';
        });

        store.select(['a']);
        actions.dissolveSelectedRows();

        expect(store.document.value.seatRows).toEqual([]);
        expect(
            store.document.value.elements.map((element) => element.seatRowId),
        ).toEqual([null, null, null, null]);
    });

    it('dissolves by id and leaves the selection', () => {
        const { store, actions } = setup([
            { id: 'r1', label: 'Row 1', groupsOnly: false },
        ]);
        store.applyMutation('seed', (draft) => {
            draft.elements[0].seatRowId = 'r1';
            draft.elements[1].seatRowId = 'r1';
        });
        store.select(['a', 'b']);

        actions.dissolveRowById('r1');

        expect(store.document.value.seatRows).toEqual([]);
        expect(store.selection.value).toEqual(['a', 'b']);
    });
});

describe('moving places between rows', () => {
    it('puts the selected places into an existing row, or out of every row', () => {
        const { store, actions } = setup([
            { id: 'r1', label: 'Row 1', groupsOnly: false },
        ]);
        store.applyMutation('seed', (draft) => {
            draft.elements[0].seatRowId = 'r1';
            draft.elements[1].seatRowId = 'r1';
        });

        store.select(['c']);
        actions.assignSelectionToRow('r1');
        expect(store.document.value.elements[2].seatRowId).toBe('r1');

        store.select(['a', 'b', 'c']);
        actions.assignSelectionToRow(null);
        expect(store.document.value.seatRows).toEqual([]);
    });
});

describe('the store', () => {
    it('drops a row when its last place is deleted, and brings it back on undo', () => {
        const { store } = setup([
            { id: 'r1', label: 'Row 1', groupsOnly: false },
        ]);
        store.applyMutation('seed', (draft) => {
            draft.elements[0].seatRowId = 'r1';
            draft.elements[1].seatRowId = 'r1';
        });

        store.removeElements(['a', 'b']);
        expect(store.document.value.seatRows).toEqual([]);

        store.undo();
        expect(store.document.value.seatRows).toHaveLength(1);
    });

    it('selects a row by selecting its places', () => {
        const { store } = setup([
            { id: 'r1', label: 'Row 1', groupsOnly: false },
        ]);
        store.applyMutation('seed', (draft) => {
            draft.elements[2].seatRowId = 'r1';
            draft.elements[0].seatRowId = 'r1';
        });

        store.selectRow('r1');

        expect([...store.selection.value].sort()).toEqual(['a', 'c']);
    });
});

describe('revealing from the checks', () => {
    it('selects an element by id and a row by the places it holds', () => {
        const { store, actions } = setup([
            { id: 'r1', label: 'Row 1', groupsOnly: false },
        ]);
        store.applyMutation('seed', (draft) => {
            draft.elements[0].seatRowId = 'r1';
            draft.elements[1].seatRowId = 'r1';
        });

        actions.selectAndReveal('c');
        expect(store.selection.value).toEqual(['c']);

        actions.selectAndReveal('r1');
        expect([...store.selection.value].sort()).toEqual(['a', 'b']);

        actions.selectAndReveal('unknown');
        expect([...store.selection.value].sort()).toEqual(['a', 'b']);
    });
});
