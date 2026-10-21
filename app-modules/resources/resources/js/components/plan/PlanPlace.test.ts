// @vitest-environment jsdom
import type { DOMWrapper } from '@vue/test-utils';
import { mount } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';
import { category, element } from './__fixtures__/orientationPlan';
import { apply, parseTransform } from './__fixtures__/svgMatrix';
import PlanPlace from './PlanPlace.vue';
import type { Orientation, Point } from './transform';
import { rotateVector } from './transform';

/**
 * D-RES-02 for one place: the shape turns with the world `<g>`, the
 * category symbol and the "mine" badge's check stay upright, and the badge
 * keeps the corner that is top-right on screen.
 */
const SVG_NS = 'http://www.w3.org/2000/svg';
const turns = [0, 1, 2, 3] as const;
const box = { minX: 1700, minY: 1200, maxX: 2500, maxY: 2000 };
const center = { x: 2100, y: 1600 };
const radius = 800 * 0.6 * 0.32;

function mountPlace(reason: 'free' | 'mine', orientation?: Orientation) {
    const svg = document.createElementNS(SVG_NS, 'svg');
    document.body.append(svg);

    return mount(PlanPlace, {
        attachTo: svg,
        props: {
            element: element({ id: 'a1', kind: 'place', x: 1700, y: 1200 }),
            origin: { x: 1700, y: 1200 },
            box,
            center,
            category,
            reason,
            orientation,
        },
    });
}

/** The point a `<use>` draws its glyph's centre at, with only the plan rotation to follow. */
function glyphCentre(
    use: Pick<DOMWrapper<Element>, 'attributes'>,
    size: number,
    o: Orientation,
): Point {
    const frame = parseTransform(use.attributes('transform'));
    const local = {
        x: Number(use.attributes('x')) + size / 2,
        y: Number(use.attributes('y')) + size / 2,
    };

    return rotateVector(apply(frame, local), o);
}

describe('PlanPlace unturned', () => {
    it('renders the markup it always did: glyphs by plain x and y, no transform', () => {
        const wrapper = mountPlace('mine');
        const symbol = wrapper.get('use[href="#seat-symbol-cat-1"]');
        const check = wrapper.get('use[href="#seat-badge-mine"]');
        const badge = wrapper.get('circle');

        expect(symbol.attributes()).toMatchObject({
            x: String(2100 - 240),
            y: String(1600 - 240),
        });
        expect(symbol.attributes('transform')).toBeUndefined();
        expect(check.attributes('transform')).toBeUndefined();
        // The top-right corner, 1.15 radii in.
        expect(Number(badge.attributes('cx'))).toBeCloseTo(
            2500 - radius * 1.15,
        );
        expect(Number(badge.attributes('cy'))).toBeCloseTo(
            1200 + radius * 1.15,
        );
    });
});

describe('PlanPlace turned', () => {
    it('keeps the category symbol centred on the place and upright, for every turn', () => {
        for (const quarterTurns of turns) {
            const o = { quarterTurns };
            const symbol = mountPlace('free', o).get(
                'use[href="#seat-symbol-cat-1"]',
            );
            const frame = parseTransform(symbol.attributes('transform'));
            const turned = rotateVector(center, o);
            const there = glyphCentre(symbol, 480, o);

            expect(there.x).toBeCloseTo(turned.x);
            expect(there.y).toBeCloseTo(turned.y);
            // Upright: the frame cancels the plan's rotation.
            expect(rotateVector({ x: frame.a, y: frame.b }, o)).toEqual({
                x: 1,
                y: 0,
            });
        }
    });

    it('moves the badge to the corner that is top-right on screen, inset the same way', () => {
        const inset = 400 - radius * 1.15;

        for (const quarterTurns of turns) {
            const o = { quarterTurns };
            const badge = mountPlace('mine', o).get('circle');
            const centre = {
                x: Number(badge.attributes('cx')),
                y: Number(badge.attributes('cy')),
            };
            const fromMiddle = rotateVector(
                { x: centre.x - center.x, y: centre.y - center.y },
                o,
            );

            // Right of and above the place's middle on screen, by the same inset at every turn.
            expect(fromMiddle.x).toBeCloseTo(inset);
            expect(fromMiddle.y).toBeCloseTo(-inset);
        }
    });

    it('keeps the badge check centred on the badge and upright, for every turn', () => {
        for (const quarterTurns of turns) {
            const o = { quarterTurns };
            const wrapper = mountPlace('mine', o);
            const badge = wrapper.get('circle');
            const check = wrapper.get('use[href="#seat-badge-mine"]');
            const turned = rotateVector(
                {
                    x: Number(badge.attributes('cx')),
                    y: Number(badge.attributes('cy')),
                },
                o,
            );
            const there = glyphCentre(check, radius * 1.3, o);

            expect(there.x).toBeCloseTo(turned.x);
            expect(there.y).toBeCloseTo(turned.y);
        }
    });
});
