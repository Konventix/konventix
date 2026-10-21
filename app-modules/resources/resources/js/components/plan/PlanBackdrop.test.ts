// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';
import { hall } from './__fixtures__/orientationPlan';
import { apply, parseTransform } from './__fixtures__/svgMatrix';
import PlanBackdrop from './PlanBackdrop.vue';
import type { Orientation, Point } from './transform';
import { rotateVector } from './transform';

/**
 * D-RES-02 for the backdrop: the shapes turn with the world `<g>`, every
 * text stays horizontal and hangs on the world point where its place on
 * screen is. The tests follow each label from its local frame through the
 * matrix the component renders and the rotation the world transform applies
 * (here: R alone, as the pan and zoom only translate and scale uniformly)
 * to where it lands on screen.
 */
const SVG_NS = 'http://www.w3.org/2000/svg';
const global = { mocks: { $t: (key: string) => key } };
const turns = [0, 1, 2, 3] as const;

function mountBackdrop(orientation?: Orientation) {
    const svg = document.createElementNS(SVG_NS, 'svg');
    document.body.append(svg);

    return mount(PlanBackdrop, {
        attachTo: svg,
        props: { document: hall.document, showLabels: true, orientation },
        global,
    });
}

function textNode(wrapper: ReturnType<typeof mount>, content: string) {
    const node = wrapper
        .findAll('text')
        .find((candidate) => candidate.text() === content);

    if (!node) {
        throw new Error(`no <text> reading "${content}"`);
    }

    return node;
}

/** Where the text's local origin lands once only the rotation of the plan applies. */
function onScreen(node: ReturnType<typeof textNode>, o: Orientation): Point {
    const frame = parseTransform(node.attributes('transform'));
    const world = apply(frame, {
        x: Number(node.attributes('x')),
        y: Number(node.attributes('y')),
    });

    return rotateVector(world, o);
}

/** The group's box as it appears on screen (R applied to the plan box). */
function screenBox(o: Orientation) {
    const corners = [
        { x: 1500, y: 1000 },
        { x: 4500, y: 1000 },
        { x: 4500, y: 2000 },
        { x: 1500, y: 2000 },
    ].map((corner) => rotateVector(corner, o));

    return {
        left: Math.min(...corners.map((c) => c.x)),
        right: Math.max(...corners.map((c) => c.x)),
        top: Math.min(...corners.map((c) => c.y)),
        bottom: Math.max(...corners.map((c) => c.y)),
    };
}

describe('PlanBackdrop unturned', () => {
    it('renders the markup it always did: plain x and y, no transform, no text-anchor on the note', () => {
        const wrapper = mountBackdrop();
        const zone = textNode(wrapper, 'Hall');
        const row = textNode(wrapper, 'Row A');
        const stage = textNode(wrapper, 'Stage');
        const note = textNode(wrapper, 'Exit');

        expect(zone.attributes()).toMatchObject({ x: '1200', y: '1000' });
        expect(row.attributes()).toMatchObject({ x: '1500', y: '900' });
        expect(stage.attributes()).toMatchObject({
            x: '6000',
            y: String(1400 + 400 / 3),
            'text-anchor': 'middle',
        });
        expect(note.attributes()).toMatchObject({ x: '8000', y: '4000' });

        for (const node of [zone, row, stage, note]) {
            expect(node.attributes('transform')).toBeUndefined();
        }

        expect(note.attributes('text-anchor')).toBeUndefined();
    });
});

describe('PlanBackdrop turned', () => {
    it('keeps the group name above the group and at its left edge on screen, for every turn', () => {
        for (const quarterTurns of turns) {
            const o = { quarterTurns };
            const box = screenBox(o);
            const row = textNode(mountBackdrop(o), 'Row A');
            const origin = onScreen(row, o);

            // The baseline sits a quarter of the label height above the
            // box's top edge on screen, at its left edge.
            expect(origin.x).toBeCloseTo(box.left);
            expect(origin.y).toBeCloseTo(box.top - 100);
        }
    });

    it('keeps the zone name inside the zone, in its top-left corner on screen', () => {
        for (const quarterTurns of turns) {
            const o = { quarterTurns };
            const corners = [
                { x: 1000, y: 500 },
                { x: 10000, y: 500 },
                { x: 10000, y: 5500 },
                { x: 1000, y: 5500 },
            ].map((corner) => rotateVector(corner, o));
            const left = Math.min(...corners.map((c) => c.x));
            const top = Math.min(...corners.map((c) => c.y));
            const origin = onScreen(textNode(mountBackdrop(o), 'Hall'), o);

            expect(origin.x).toBeCloseTo(left + 200);
            expect(origin.y).toBeCloseTo(top + 500);
        }
    });

    it('stands every text upright: a frame that cancels the plan rotation', () => {
        for (const quarterTurns of turns) {
            const o = { quarterTurns };
            const wrapper = mountBackdrop(o);

            for (const content of ['Hall', 'Row A', 'Stage', 'Exit']) {
                const frame = parseTransform(
                    textNode(wrapper, content).attributes('transform'),
                );
                const linear = (v: Point) =>
                    rotateVector(
                        {
                            x: frame.a * v.x + frame.c * v.y,
                            y: frame.b * v.x + frame.d * v.y,
                        },
                        o,
                    );

                // Right stays right, down stays down: no turn, no mirror.
                expect(linear({ x: 1, y: 0 })).toEqual({ x: 1, y: 0 });
                expect(linear({ x: 0, y: 1 })).toEqual({ x: 0, y: 1 });
            }
        }
    });

    it('centres the stage name on the stage, whichever way it is turned', () => {
        for (const quarterTurns of turns) {
            const o = { quarterTurns };
            const stage = textNode(mountBackdrop(o), 'Stage');
            const origin = onScreen(stage, o);
            const middle = rotateVector({ x: 6000, y: 1400 }, o);

            expect(origin.x).toBeCloseTo(middle.x);
            expect(origin.y).toBeCloseTo(middle.y + 400 / 3);
            expect(stage.attributes('text-anchor')).toBe('middle');
        }
    });

    it('keeps a turned note on the middle of where its text lies in the plan', () => {
        const width = 4 * 300 * 0.55;

        for (const quarterTurns of [1, 2, 3] as const) {
            const o = { quarterTurns };
            const note = textNode(mountBackdrop(o), 'Exit');
            const origin = onScreen(note, o);
            // The text's middle in the plan, a third of its height above the baseline.
            const middle = rotateVector(
                { x: 8000 + width / 2, y: 4000 - 105 },
                o,
            );

            expect(note.attributes('text-anchor')).toBe('middle');
            expect(origin.x).toBeCloseTo(middle.x);
            expect(origin.y).toBeCloseTo(middle.y + 105);
        }
    });
});
