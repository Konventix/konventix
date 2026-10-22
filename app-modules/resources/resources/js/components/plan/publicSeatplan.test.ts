import { describe, expect, it } from 'vitest';
import { element, hall } from './__fixtures__/orientationPlan';
import {
    ownPlaceLabels,
    placeCounts,
    rowBlockStateTexts,
    rowBlockTitles,
    sceneAvailability,
    seatNameWords,
    shownPlan,
    shownSeatNames,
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
            rowBlocked: 0,
            total: 2,
        });
    });

    it('counts an unknown place as blocked and ignores a stale id in the answer', () => {
        expect(placeCounts(hall, { a1: 'free', gone: 'free' })).toEqual({
            free: 1,
            occupied: 0,
            blocked: 1,
            rowBlocked: 0,
            total: 2,
        });
    });

    it('counts the places a row ticket blocks apart from any other block (ADR-0090)', () => {
        expect(
            placeCounts(hall, { a1: 'blocked', a2: 'blocked' }, [
                { placeIds: ['a1'], groupName: null },
            ]),
        ).toEqual({
            free: 0,
            occupied: 0,
            blocked: 1,
            rowBlocked: 1,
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

describe('seatNameWords and shownSeatNames (ADR-0089)', () => {
    const names = {
        a1: { username: 'berta', profileUrl: '/u/berta' },
        a2: { username: 'carl', profileUrl: null },
        gone: { username: 'ghost', profileUrl: null },
    };

    it('writes @handle for each named place that is still occupied', () => {
        expect(
            seatNameWords(hall, { a1: 'occupied', a2: 'occupied' }, names),
        ).toEqual({ a1: '@berta', a2: '@carl' });
    });

    it('drops a name whose place the plan does not draw, and one whose place is no longer occupied', () => {
        const occupancy = {
            a1: 'free',
            a2: 'occupied',
            gone: 'occupied',
        } as const;

        expect(seatNameWords(hall, occupancy, names)).toEqual({ a2: '@carl' });
        expect(Object.keys(shownSeatNames(hall, occupancy, names))).toEqual([
            'a2',
        ]);
    });

    it('keeps the profile link with the list entry and says nothing without names', () => {
        expect(
            shownSeatNames(hall, { a1: 'occupied', a2: 'occupied' }, names).a1,
        ).toEqual({ username: 'berta', profileUrl: '/u/berta' });
        expect(seatNameWords(hall, { a1: 'occupied' }, {})).toEqual({});
    });
});

describe('a row ticket on the public plan (ADR-0090, D-RES-14)', () => {
    const occupancy = { a1: 'blocked', a2: 'blocked' } as const;

    it('words a blocked row place as blocked by a row ticket, and nothing more while the answer carries no group name', () => {
        expect(
            rowBlockTitles(
                hall,
                occupancy,
                [{ placeIds: ['a1', 'a2'], groupName: null }],
                {},
            ),
        ).toEqual({
            a1: 'A-1: Blocked by row ticket',
            a2: 'A-2: Blocked by row ticket',
        });
    });

    it('adds the group name and the handle of a picked seat, in that order', () => {
        const titles = rowBlockTitles(
            hall,
            occupancy,
            [{ placeIds: ['a1', 'a2'], groupName: 'Clan XY' }],
            { a1: { username: 'berta', profileUrl: null } },
        );

        expect(titles.a1).toBe('A-1: Blocked by row ticket · Clan XY · @berta');
        // An unpicked seat names nobody: the group name alone.
        expect(titles.a2).toBe('A-2: Blocked by row ticket · Clan XY');
    });

    it("leaves a block that is not a row ticket's alone, and a place the occupancy no longer calls blocked", () => {
        expect(
            rowBlockTitles(
                hall,
                { a1: 'blocked', a2: 'free' },
                [{ placeIds: ['a1', 'a2'], groupName: null }],
                {},
            ),
        ).toEqual({ a1: 'A-1: Blocked by row ticket' });
        expect(rowBlockTitles(hall, occupancy, [], {})).toEqual({});
    });

    it('says the state in the list with the group name, leaving the handle to its own line', () => {
        expect(
            rowBlockStateTexts(hall, occupancy, [
                { placeIds: ['a1'], groupName: 'Clan XY' },
            ]),
        ).toEqual({ a1: 'Blocked by row ticket · Clan XY' });
    });

    it('names a picked seat of a row on its place, as it names an occupied one, and no unpicked one', () => {
        const names = {
            a1: { username: 'berta', profileUrl: '/u/berta' },
            a2: { username: 'carl', profileUrl: null },
        };
        const blocks = [{ placeIds: ['a1'], groupName: null }];

        // Only a1 is in a row block: a2 is an ordinary block, and a blocked place nobody holds has no name to show.
        expect(seatNameWords(hall, occupancy, names, blocks)).toEqual({
            a1: '@berta',
        });
        expect(
            Object.keys(shownSeatNames(hall, occupancy, names, blocks)),
        ).toEqual(['a1']);
        // Without the block's say-so a blocked place carries no handle.
        expect(seatNameWords(hall, occupancy, names)).toEqual({});
    });

    it("keeps the viewer's own seat mine and the rest of their row blocked", () => {
        expect(sceneAvailability(hall, occupancy, ['a1'])).toEqual({
            a1: 'mine',
            a2: 'unavailable',
        });
    });
});
