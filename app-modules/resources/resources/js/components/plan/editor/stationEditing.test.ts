import { describe, expect, it } from 'vitest';
import type { PlanDocument } from './document';
import { newElement } from './document';
import { stationAt } from './planEditing';
import { usePlanEditorActions } from './usePlanEditorActions';
import { createPlanStore } from './usePlanStore';

/**
 * The editor's station tool (ADR-0086): the element a click creates, and the
 * store/action path from the tool to a selected station in the document.
 */
let counter = 0;
const newId = (): string => `S${String(++counter).padStart(25, '0')}`;

function emptyDocument(): PlanDocument {
    return {
        schema: 'konventix.plan/v1',
        elements: [],
        seatRows: [],
    } as PlanDocument;
}

describe('stationAt', () => {
    it('is a named point of the chosen type at the clicked place, active, looking up', () => {
        const station = stationAt(
            { x: 4200, y: 1800 },
            'coffee_bar',
            'Coffee bar',
            newId,
        );

        expect(station).toMatchObject({
            kind: 'station',
            parentId: null,
            label: 'Coffee bar',
            stationType: 'coffee_bar',
            active: true,
            x: 4200,
            y: 1800,
            rotation: 0,
        });
        expect(station.shape.type).toBe('point');
        expect(station.shape.radius).toBe(400);
    });
});

describe('the station tool', () => {
    it("places a station of the store's station type at the root and selects it", () => {
        const store = createPlanStore(emptyDocument());
        const actions = usePlanEditorActions(store, [], () => undefined);

        store.tool.value = 'station';
        store.stationType.value = 'pickup';
        actions.createAt({ x: 1000, y: 2000 });

        const [station] = store.document.value.elements;

        expect(store.document.value.elements).toHaveLength(1);
        expect(station).toMatchObject({
            kind: 'station',
            stationType: 'pickup',
            parentId: null,
            x: 1000,
            y: 2000,
        });
        expect(store.selection.value).toEqual([station.id]);
        expect(store.isDirty.value).toBe(true);
    });

    it('places at the root even when a group is selected, and needs no category', () => {
        const store = createPlanStore({
            schema: 'konventix.plan/v1',
            elements: [newElement('group', 'g1', { label: 'A' })],
            seatRows: [],
        } as PlanDocument);
        const actions = usePlanEditorActions(store, [], () => undefined);

        store.select(['g1']);
        store.tool.value = 'station';
        actions.createAt({ x: 500, y: 500 });

        expect(store.document.value.elements[1]).toMatchObject({
            kind: 'station',
            parentId: null,
        });
    });
});
