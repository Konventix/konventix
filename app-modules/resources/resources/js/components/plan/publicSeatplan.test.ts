import { describe, expect, it } from 'vitest';
import { element, hall } from './__fixtures__/orientationPlan';
import {
    ownPlaceLabels,
    placeCounts,
    sceneAvailability,
    shownPlan,
} from './publicSeatplan';

/**
 * The pure rules of the public seat plan block (D-RES-07): which elements a
 * block shows, the state map the read-only scene gets, the counts the summary
 * speaks and the labels of the viewer's own places.
 */
type Plan = Konventix.Resources.Data.PlanViewData;

const withStation: Plan = {
    ...hall,
    document: {
        ...hall.document,
        elements: [
            ...hall.document.elements,
            element({
                id: 'desk',
                kind: 'station',
                label: 'Infopoint',
                stationType: 'infopoint',
                active: true,
            }),
        ],
    },
};

const kinds = (plan: Plan): string[] =>
    plan.document.elements.map((e) => e.kind);

describe('shownPlan', () => {
    it('returns the very plan when everything is shown', () => {
        expect(
            shownPlan(withStation, { stations: true, annotations: true }),
        ).toBe(withStation);
    });

    it('takes out the stations a block was told not to show, and only those', () => {
        const plan = shownPlan(withStation, {
            stations: false,
            annotations: true,
        });

        expect(kinds(plan)).not.toContain('station');
        expect(kinds(plan)).toContain('annotation');
        expect(plan.document.elements).toHaveLength(
            withStation.document.elements.length - 1,
        );
    });

    it('takes out the annotations a block was told not to show, and only those', () => {
        const plan = shownPlan(withStation, {
            stations: true,
            annotations: false,
        });

        expect(kinds(plan)).not.toContain('annotation');
        expect(kinds(plan)).toContain('station');
    });

    it("keeps the plan's own fields and leaves the original untouched", () => {
        const plan = shownPlan(withStation, {
            stations: false,
            annotations: false,
        });

        expect(plan.id).toBe(withStation.id);
        expect(plan.widthMm).toBe(withStation.widthMm);
        expect(kinds(withStation)).toContain('station');
        expect(kinds(withStation)).toContain('annotation');
    });
});

describe('sceneAvailability', () => {
    it("speaks the scene's vocabulary: occupied is booked, blocked is unavailable", () => {
        expect(sceneAvailability(hall, { a1: 'free', a2: 'occupied' })).toEqual(
            { a1: 'free', a2: 'booked' },
        );
        expect(sceneAvailability(hall, { a1: 'blocked', a2: 'free' })).toEqual({
            a1: 'unavailable',
            a2: 'free',
        });
    });

    it('does not claim a place free that the answer does not know', () => {
        expect(sceneAvailability(hall, { a1: 'free' })).toEqual({
            a1: 'free',
            a2: 'unavailable',
        });
    });

    it("marks the viewer's own places mine, whatever the map says", () => {
        expect(
            sceneAvailability(hall, { a1: 'occupied', a2: 'free' }, ['a1']),
        ).toEqual({ a1: 'mine', a2: 'free' });
    });

    it('covers places only: a zone or a stage has no state', () => {
        expect(Object.keys(sceneAvailability(hall, {}))).toEqual(['a1', 'a2']);
    });
});

describe('placeCounts', () => {
    it("counts the plan's own places by state", () => {
        expect(placeCounts(hall, { a1: 'free', a2: 'occupied' })).toEqual({
            free: 1,
            occupied: 1,
            blocked: 0,
            total: 2,
        });
    });

    it('counts an unknown place as blocked and ignores a stale id in the answer', () => {
        expect(placeCounts(hall, { a1: 'free', gone: 'free' })).toEqual({
            free: 1,
            occupied: 0,
            blocked: 1,
            total: 2,
        });
    });
});

describe('ownPlaceLabels', () => {
    it("names the viewer's places in plan order", () => {
        expect(ownPlaceLabels(hall, ['a2', 'a1'])).toEqual(['A-1', 'A-2']);
        expect(ownPlaceLabels(hall, ['a2'])).toEqual(['A-2']);
        expect(ownPlaceLabels(hall, ['unknown'])).toEqual([]);
    });
});
