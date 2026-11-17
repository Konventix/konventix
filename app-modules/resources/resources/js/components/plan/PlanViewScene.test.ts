// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';
import { category, hall } from './__fixtures__/orientationPlan';
import { HIGHLIGHT_PAD_MM } from './highlights';
import PlanViewScene from './PlanViewScene.vue';

/**
 * F3c (D-RES-04): the places a desk or a dialog points at are ringed on the
 * organiser's plan — centred on the place, clearing its box, one ring per
 * place, none for an id the plan does not draw — and the other rings (the
 * station the view looks from, the place whose details are open) stay as they
 * were.
 */
const global = { mocks: { $t: (key: string) => key } };

function mountScene(props: Record<string, unknown> = {}) {
    return mount(PlanViewScene, {
        props: {
            plan: hall,
            categories: [category],
            states: {},
            viewpointStation: null,
            selectedPlaceId: null,
            orientation: { quarterTurns: 0 },
            view: null,
            ...props,
        },
        global,
    });
}

describe('PlanViewScene highlights', () => {
    it('draws no highlight unless asked', () => {
        const wrapper = mountScene();

        expect(wrapper.findAll('[data-highlight-ring]')).toHaveLength(0);
        expect(wrapper.findAll('[data-selected-ring]')).toHaveLength(0);
    });

    it('rings each highlighted place on its middle, clearing the seat', () => {
        const wrapper = mountScene({ highlightedPlaceIds: ['a1', 'a2'] });
        const rings = wrapper.findAll('[data-highlight-ring]');

        expect(
            rings.map((ring) => ring.attributes('data-highlight-ring')),
        ).toEqual(['a1', 'a2']);
        // A-1 is 800 x 800 at (1700, 1200): middle (2100, 1600), radius over half its diagonal.
        expect(rings[0].attributes('cx')).toBe('2100');
        expect(rings[0].attributes('cy')).toBe('1600');
        expect(Number(rings[0].attributes('r'))).toBeGreaterThanOrEqual(
            Math.hypot(800, 800) / 2 + HIGHLIGHT_PAD_MM - 1,
        );
        expect(rings[1].attributes('cx')).toBe('3100');
    });

    it('rings with the accent token and a stroke that does not scale with the zoom', () => {
        const ring = mountScene({ highlightedPlaceIds: ['a1'] }).get(
            '[data-highlight-ring]',
        );

        expect(ring.classes()).toContain('stroke-accent');
        expect(ring.attributes('vector-effect')).toBe('non-scaling-stroke');
    });

    it('ignores an id the plan does not draw and anything that is not a place', () => {
        const wrapper = mountScene({
            highlightedPlaceIds: ['elsewhere', 'stage', 'a2'],
        });

        expect(
            wrapper
                .findAll('[data-highlight-ring]')
                .map((ring) => ring.attributes('data-highlight-ring')),
        ).toEqual(['a2']);
    });

    it('keeps the ring of the place whose details are open besides the highlights', () => {
        const wrapper = mountScene({
            highlightedPlaceIds: ['a1'],
            selectedPlaceId: 'a2',
        });

        expect(wrapper.findAll('[data-highlight-ring]')).toHaveLength(1);
        expect(wrapper.findAll('[data-selected-ring]')).toHaveLength(1);
    });

    it('moves the highlights with the plan when the turn changes: they sit in plan millimetres', async () => {
        const wrapper = mountScene({ highlightedPlaceIds: ['a1'] });
        const before = wrapper.get('[data-highlight-ring]').attributes();

        await wrapper.setProps({ orientation: { quarterTurns: 2 } });

        // The ring is drawn inside the world transform: its own numbers do not change.
        const after = wrapper.get('[data-highlight-ring]').attributes();

        expect([after.cx, after.cy, after.r]).toEqual([
            before.cx,
            before.cy,
            before.r,
        ]);
        expect(wrapper.get('svg').attributes('data-quarter-turns')).toBe('2');
    });
});

/**
 * A row ticket's row on the organiser's plan (ADR-0090, D-RES-14): the places
 * the host hands over as unavailable are blocked, the booked rows are outlined
 * with their label, state and group name as text, and a hover says row, ticket,
 * group and occupant — or "seat not picked".
 */
describe('PlanViewScene row tickets', () => {
    const seatRow = (picked: boolean) => ({
        id: 'r3',
        label: 'Reihe 3',
        groupName: 'Clan XY',
        claimId: 'claim-1',
        picked,
        canEditGroupName: false,
    });
    const entry = (
        overrides: Partial<Konventix.Resources.Data.PlanOccupancyPlaceData>,
    ): Konventix.Resources.Data.PlanOccupancyPlaceData => ({
        state: 'booked',
        holderType: 'registration',
        registrationId: 'reg-1',
        bookingId: 'b1',
        holderName: null,
        holderUsername: null,
        registrationUrl: null,
        competitionEntries: [],
        seatRow: null,
        ...overrides,
    });
    const rowPlan = {
        ...hall,
        document: {
            ...hall.document,
            seatRows: [
                { id: 'r3', label: 'Reihe 3', groupsOnly: false },
                { id: 'r4', label: 'Reihe 4', groupsOnly: false },
            ],
            elements: hall.document.elements.map((e) =>
                e.id === 'a1' || e.id === 'a2' ? { ...e, seatRowId: 'r3' } : e,
            ),
        },
    };
    const occupancy = {
        a1: entry({ holderName: 'Anna Beispiel', seatRow: seatRow(true) }),
        a2: entry({ seatRow: seatRow(false) }),
    };

    it('outlines a booked row with its label, state and group name, and leaves a free row to the editor', () => {
        const wrapper = mountScene({
            plan: rowPlan,
            occupancy,
            states: { a1: 'unavailable', a2: 'unavailable' },
        });

        expect(
            wrapper
                .findAll('[data-row-id]')
                .map((row) => row.attributes('data-row-id')),
        ).toEqual(['r3']);
    });

    it('says the row, the ticket, the group and the occupant on a picked seat, and "seat not picked" on the rest', () => {
        const wrapper = mountScene({ plan: rowPlan, occupancy });

        expect(wrapper.get('[data-place-id="a1"] title').text()).toBe(
            'A-1: Reihe 3 · Row ticket · Clan XY · Anna Beispiel',
        );
        expect(wrapper.get('[data-place-id="a2"] title').text()).toBe(
            'A-2: Reihe 3 · Row ticket · Clan XY · Seat not picked',
        );
    });

    it('draws nothing of the kind for a plan with no row ticket', () => {
        const wrapper = mountScene();

        expect(wrapper.findAll('[data-row-id]')).toHaveLength(0);
        expect(wrapper.get('[data-place-id="a1"] title').text()).toBe('A-1');
    });
});
