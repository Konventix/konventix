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
