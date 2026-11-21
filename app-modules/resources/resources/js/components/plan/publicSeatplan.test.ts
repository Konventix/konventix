import { describe, expect, it } from 'vitest';
import { category, element, hall } from './__fixtures__/orientationPlan';
import {
    highlightedSeats,
    ownPlaceLabels,
    placeCounts,
    rowBlockStateTexts,
    rowBlockTitles,
    sceneAvailability,
    seatCardOf,
    seatCardProfileUrl,
    seatNameWords,
    shownPlan,
    shownSeatNames,
    viewerSeatNames,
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
                { placeIds: ['a1'], groupName: null, rowLabel: null },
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
                [{ placeIds: ['a1', 'a2'], groupName: null, rowLabel: null }],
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
            [{ placeIds: ['a1', 'a2'], groupName: 'Clan XY', rowLabel: null }],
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
                [{ placeIds: ['a1', 'a2'], groupName: null, rowLabel: null }],
                {},
            ),
        ).toEqual({ a1: 'A-1: Blocked by row ticket' });
        expect(rowBlockTitles(hall, occupancy, [], {})).toEqual({});
    });

    it('says the state in the list with the group name, leaving the handle to its own line', () => {
        expect(
            rowBlockStateTexts(hall, occupancy, [
                { placeIds: ['a1'], groupName: 'Clan XY', rowLabel: null },
            ]),
        ).toEqual({ a1: 'Blocked by row ticket · Clan XY' });
    });

    it('names a picked seat of a row on its place, as it names an occupied one, and no unpicked one', () => {
        const names = {
            a1: { username: 'berta', profileUrl: '/u/berta' },
            a2: { username: 'carl', profileUrl: null },
        };
        const blocks = [{ placeIds: ['a1'], groupName: null, rowLabel: null }];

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

describe('seatCardOf (D-RES-16, ADR-0093)', () => {
    const names = {
        a1: { username: 'berta', profileUrl: '/u/berta' },
        a2: { username: 'carl', profileUrl: null },
    };
    const card = (
        occupancy: Record<string, 'free' | 'occupied' | 'blocked'>,
        options: {
            names?: Record<
                string,
                { username: string; profileUrl: string | null }
            >;
            blocks?: Parameters<typeof seatCardOf>[4];
            own?: string[];
            place?: string;
        } = {},
    ) =>
        seatCardOf(
            hall,
            [category],
            occupancy,
            options.names ?? {},
            options.blocks ?? [],
            options.own ?? [],
            options.place ?? 'a1',
        );

    it('says the label, the category and a free place as Free', () => {
        expect(card({ a1: 'free' })).toEqual({
            placeId: 'a1',
            label: 'A-1',
            category: 'Standard',
            state: 'free',
            stateText: 'Free',
            handle: null,
            guestProfileUrl: null,
            rowTicket: null,
        });
    });

    it("says only Taken for an occupied place nobody is named on: the event's switch is off or the person did not agree", () => {
        const taken = card({ a1: 'occupied' });

        expect(taken?.stateText).toBe('Taken');
        expect(taken?.state).toBe('taken');
        expect(taken?.handle).toBeNull();
    });

    it('names the person the occupancy names, with the link a guest may follow', () => {
        const taken = card({ a1: 'occupied' }, { names });

        expect(taken?.handle).toBe('berta');
        expect(taken?.guestProfileUrl).toBe('/u/berta');
        expect(card({ a2: 'occupied' }, { names, place: 'a2' })).toMatchObject({
            handle: 'carl',
            guestProfileUrl: null,
        });
    });

    it("names nobody on a place the occupancy no longer calls occupied, or on a blocked one that is not a row ticket's", () => {
        expect(card({ a1: 'free' }, { names })?.handle).toBeNull();
        expect(card({ a1: 'blocked' }, { names })?.handle).toBeNull();
        expect(card({ a1: 'blocked' }, { names })?.stateText).toBe(
            'Unavailable',
        );
    });

    it("says Yours for the viewer's own place", () => {
        const mine = card({ a1: 'occupied' }, { own: ['a1'] });

        expect(mine?.state).toBe('mine');
        expect(mine?.stateText).toBe('Yours');
    });

    it('shows the row ticket of a place of a booked row, with its row label and the group name where the answer has one', () => {
        const blocks = [
            { placeIds: ['a1', 'a2'], groupName: 'Clan XY', rowLabel: 'Row C' },
        ];
        const row = card({ a1: 'blocked', a2: 'blocked' }, { blocks });

        expect(row?.stateText).toBe('Blocked by row ticket');
        expect(row?.rowTicket).toEqual({
            rowLabel: 'Row C',
            groupName: 'Clan XY',
        });
        expect(row?.handle).toBeNull();
    });

    it("leaves out the group name when the event's switch is off, and keeps the row label", () => {
        const blocks = [
            { placeIds: ['a1'], groupName: null, rowLabel: 'Row C' },
        ];

        expect(card({ a1: 'blocked' }, { blocks })?.rowTicket).toEqual({
            rowLabel: 'Row C',
            groupName: null,
        });
    });

    it('names the holder of a picked seat of a row, and no one on an unpicked one', () => {
        const blocks = [
            { placeIds: ['a1', 'a2'], groupName: null, rowLabel: 'Row C' },
        ];
        const occupancy = { a1: 'blocked', a2: 'blocked' } as const;
        const picked = { a1: names.a1 };

        expect(card(occupancy, { blocks, names: picked })?.handle).toBe(
            'berta',
        );
        expect(
            card(occupancy, { blocks, names: picked, place: 'a2' })?.handle,
        ).toBeNull();
    });

    it("keeps the viewer's own seat in a row theirs, with the row ticket still shown", () => {
        const blocks = [
            { placeIds: ['a1', 'a2'], groupName: null, rowLabel: 'Row C' },
        ];
        const mine = card(
            { a1: 'blocked', a2: 'blocked' },
            { blocks, own: ['a1'] },
        );

        expect(mine?.stateText).toBe('Yours');
        expect(mine?.rowTicket?.rowLabel).toBe('Row C');
    });

    it('does not take a row block as a say-so when the occupancy no longer calls the place blocked', () => {
        const blocks = [
            { placeIds: ['a1'], groupName: 'Clan XY', rowLabel: 'Row C' },
        ];

        expect(card({ a1: 'free' }, { blocks })?.rowTicket).toBeNull();
    });

    it('is null for a place the plan does not draw and for an element that is not a place', () => {
        expect(card({}, { place: 'gone' })).toBeNull();
        expect(card({}, { place: 'stage' })).toBeNull();
    });
});

describe('seatCardProfileUrl (D-RES-18)', () => {
    const named = { handle: 'berta', guestProfileUrl: '/u/berta' };
    const unlinked = { handle: 'carl', guestProfileUrl: null };

    it('links a guest to what the shared answer says, whatever the viewer links hold', () => {
        expect(seatCardProfileUrl(named, {}, false)).toBe('/u/berta');
        expect(seatCardProfileUrl(unlinked, {}, false)).toBeNull();
        expect(seatCardProfileUrl(named, { berta: null }, false)).toBe(
            '/u/berta',
        );
    });

    it("lets a signed-in viewer's own answer replace the guest link: more profiles open to a member", () => {
        expect(seatCardProfileUrl(unlinked, { carl: '/u/carl' }, true)).toBe(
            '/u/carl',
        );
    });

    it('lets that answer take a link away, which the server only does when the viewer may not follow it', () => {
        expect(seatCardProfileUrl(named, { berta: null }, true)).toBeNull();
    });

    it("keeps the guest link until the viewer's answer has arrived", () => {
        expect(seatCardProfileUrl(named, {}, true)).toBe('/u/berta');
        expect(seatCardProfileUrl(unlinked, {}, true)).toBeNull();
    });

    it('links nobody when the card has no handle', () => {
        expect(
            seatCardProfileUrl(
                { handle: null, guestProfileUrl: null },
                { berta: '/u/berta' },
                true,
            ),
        ).toBeNull();
    });
});

describe('seatCardProfileUrl: handles named like inherited properties', () => {
    it('reads only own answers, so a handle such as "constructor" keeps its guest link', () => {
        expect(
            seatCardProfileUrl(
                { handle: 'constructor', guestProfileUrl: '/u/constructor' },
                {},
                true,
            ),
        ).toBe('/u/constructor');
        expect(
            seatCardProfileUrl(
                { handle: 'constructor', guestProfileUrl: '/u/constructor' },
                { constructor: null } as Record<string, string | null>,
                true,
            ),
        ).toBeNull();
    });
});

describe('viewerSeatNames (D-RES-19)', () => {
    const names = {
        a1: { username: 'berta', profileUrl: null },
        a2: { username: 'carl', profileUrl: '/u/carl' },
        b1: { username: 'dora', profileUrl: '/u/dora' },
    };

    it('hands a guest the names as they are, whatever links the viewer holds', () => {
        expect(viewerSeatNames(names, { berta: '/u/berta' }, false)).toBe(
            names,
        );
    });

    it('hands a signed-in viewer the names as they are until an answer has arrived', () => {
        expect(viewerSeatNames(names, {}, true)).toBe(names);
    });

    it("puts the viewer's link on a handle the guest could not open", () => {
        expect(viewerSeatNames(names, { berta: '/u/berta' }, true).a1).toEqual({
            username: 'berta',
            profileUrl: '/u/berta',
        });
    });

    it("takes a guest link away where the viewer's answer says null", () => {
        expect(viewerSeatNames(names, { carl: null }, true).a2).toEqual({
            username: 'carl',
            profileUrl: null,
        });
    });

    it('keeps the guest link of a handle the answer does not cover, and adds no one', () => {
        const shown = viewerSeatNames(names, { berta: '/u/berta' }, true);

        expect(shown.a2.profileUrl).toBe('/u/carl');
        expect(shown.b1.profileUrl).toBe('/u/dora');
        expect(Object.keys(shown)).toEqual(['a1', 'a2', 'b1']);
        // The input is not touched: it is the block's cached names.
        expect(names.a1.profileUrl).toBeNull();
    });

    it('answers the same link as the card does for the same handle', () => {
        const links = { berta: '/u/berta', carl: null };

        for (const [placeId, name] of Object.entries(names)) {
            expect(
                viewerSeatNames(names, links, true)[placeId].profileUrl,
            ).toBe(
                seatCardProfileUrl(
                    { handle: name.username, guestProfileUrl: name.profileUrl },
                    links,
                    true,
                ),
            );
        }
    });
});

describe('highlightedSeats', () => {
    const names = {
        a1: { username: 'KarlA', profileUrl: null },
        a2: { username: 'someone', profileUrl: null },
    };

    it('finds the named places of the handles a link asks for, without case, in plan order', () => {
        expect(highlightedSeats(hall, names, ['karla', 'big.coda'])).toEqual([
            { placeId: 'a1', label: 'A-1', username: 'KarlA' },
        ]);
    });

    it('finds nobody the plan does not name, and nothing without handles', () => {
        expect(highlightedSeats(hall, {}, ['KarlA'])).toEqual([]);
        expect(highlightedSeats(hall, names, [])).toEqual([]);
    });
});
