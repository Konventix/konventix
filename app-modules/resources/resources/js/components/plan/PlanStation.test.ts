// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';
import { hall } from './__fixtures__/orientationPlan';
import { apply, parseTransform } from './__fixtures__/svgMatrix';
import PlanBackdrop from './PlanBackdrop.vue';
import PlanStation from './PlanStation.vue';
import { labelSide } from './stations';
import type { Orientation } from './transform';
import { IDENTITY_ORIENTATION, rotateVector } from './transform';

/**
 * ADR-0086: a station is a disc with its type's icon, an arrow that turns by
 * the world heading, and — only when the scene says labels are legible — its
 * name. A station switched off is drawn muted and dashed and says so in its
 * tooltip.
 */
type Element = Konventix.Resources.Data.PlanElementData;

function station(overrides: Partial<Element> = {}): Element {
    return {
        id: 'station-1',
        kind: 'station',
        parentId: null,
        ref: null,
        label: 'Goods pickup',
        layer: 'default',
        x: 0,
        y: 0,
        rotation: 0,
        shape: {
            type: 'point',
            w: null,
            h: null,
            radius: 400,
            rx: null,
            ry: null,
            points: null,
        },
        locked: false,
        originId: null,
        token: null,
        layout: null,
        labelSchema: null,
        resourceTypeId: null,
        accessible: false,
        detached: false,
        blocked: false,
        seatRowId: null,
        fixtureType: null,
        text: null,
        fontSizeMm: null,
        stationType: 'pickup',
        active: true,
        ...overrides,
    };
}

function render(
    element: Element,
    heading: number,
    showLabel = true,
    origin = { x: 5000, y: 2000 },
    orientation: Orientation = IDENTITY_ORIENTATION,
) {
    return mount(PlanStation, {
        props: { element, origin, heading, showLabel, orientation },
    });
}

/** The 2x2 part of an SVG `matrix(a b c d e f)`, as [[a, c], [b, d]]. */
function linearPart(transform: string): number[][] {
    const [a, b, c, d] = transform
        .replace('matrix(', '')
        .replace(')', '')
        .split(' ')
        .map(Number);

    return [
        [a, c],
        [b, d],
    ];
}

function multiply(left: number[][], right: number[][]): number[][] {
    return left.map((row) =>
        right[0].map((_, column) =>
            row.reduce((sum, value, k) => sum + value * right[k][column], 0),
        ),
    );
}

describe('PlanStation', () => {
    it('sits at its origin and turns only the arrow by the heading', () => {
        const wrapper = render(station(), 90);
        const arrow = wrapper.get('[data-station-arrow]');

        expect(wrapper.get('g > g').attributes('transform')).toBe(
            'translate(5000 2000)',
        );
        expect(arrow.attributes('transform')).toBe('rotate(90)');
        expect(
            wrapper.get('[data-station-id]').attributes('data-heading'),
        ).toBe('90');
        expect(wrapper.get('circle').attributes('transform')).toBeUndefined();
    });

    it('names the station, its type and its heading in the tooltip', () => {
        const title = render(station(), 180).get('title').text();

        expect(title).toContain('Goods pickup (Pickup point)');
        expect(title).toContain('Heading: down');
        expect(title).not.toContain('Inactive');
    });

    it('prints the name only when labels are legible', () => {
        expect(render(station(), 0, true).find('text').text()).toBe(
            'Goods pickup',
        );
        expect(render(station(), 0, false).find('text').exists()).toBe(false);
    });

    it('draws a switched-off station muted and dashed and says so', () => {
        const wrapper = render(station({ active: false }), 0);

        expect(wrapper.get('[data-station-id]').attributes('opacity')).toBe(
            '0.55',
        );
        expect(wrapper.get('circle').attributes('stroke-dasharray')).toBe(
            '120 80',
        );
        expect(wrapper.get('title').text()).toContain('Inactive');
    });

    it('treats an absent active flag as active', () => {
        const wrapper = render(station({ active: null }), 0);

        expect(wrapper.get('[data-station-id]').attributes('opacity')).toBe(
            '1',
        );
        expect(
            wrapper.get('circle').attributes('stroke-dasharray'),
        ).toBeUndefined();
    });

    it("draws the type's icon and a generic one for a type it does not know", () => {
        const known = render(station({ stationType: 'coffee_bar' }), 0);
        const unknown = render(station({ stationType: 'sauna' as never }), 0);

        expect(known.find('svg.lucide-coffee').exists()).toBe(true);
        expect(unknown.find('svg.lucide-map-pin').exists()).toBe(true);
    });
    describe('under a turned view (D-RES-02)', () => {
        it('adds no transform to the upright group when the plan is not turned', () => {
            const wrapper = render(station(), 0);

            expect(
                wrapper.get('[data-station-upright]').attributes('transform'),
            ).toBeUndefined();
        });

        it.each([1, 2, 3] as const)(
            "keeps the icon and the name upright at %i quarter turn(s): the plan's turn and the group's counter-rotation cancel",
            (quarterTurns) => {
                const wrapper = render(
                    station(),
                    90,
                    true,
                    { x: 5000, y: 2000 },
                    { quarterTurns },
                );
                const transform = wrapper
                    .get('[data-station-upright]')
                    .attributes('transform');

                expect(transform).toBeDefined();

                // The world `<g>` turns by quarterTurns x 90 degrees clockwise
                // (SVG rotate); the label group sits inside it.
                const angle = (quarterTurns * 90 * Math.PI) / 180;
                const world = [
                    [Math.cos(angle), -Math.sin(angle)],
                    [Math.sin(angle), Math.cos(angle)],
                ];
                const onScreen = multiply(
                    world,
                    linearPart(transform as string),
                );

                expect(onScreen[0][0]).toBeCloseTo(1, 9);
                expect(onScreen[1][1]).toBeCloseTo(1, 9);
                expect(onScreen[0][1]).toBeCloseTo(0, 9);
                expect(onScreen[1][0]).toBeCloseTo(0, 9);
                // Text and icon live inside that group, not outside it.
                expect(
                    wrapper.get('[data-station-upright]').find('text').text(),
                ).toBe('Goods pickup');
                expect(
                    wrapper
                        .get('[data-station-upright]')
                        .find('svg.lucide')
                        .exists(),
                ).toBe(true);
            },
        );

        it('turns the arrow with the plan: it stays outside the counter-rotated group and keeps its heading', () => {
            const wrapper = render(
                station(),
                90,
                true,
                { x: 0, y: 0 },
                {
                    quarterTurns: 1,
                },
            );

            expect(
                wrapper
                    .get('[data-station-upright]')
                    .find('[data-station-arrow]')
                    .exists(),
            ).toBe(false);
            expect(
                wrapper.get('[data-station-arrow]').attributes('transform'),
            ).toBe('rotate(90)');
        });

        it('puts the name on the screen side away from the arrow', () => {
            // Heading 0 looks up unturned: the name goes below the disc (positive y).
            const below = render(station(), 0).get('text');
            // Turned half a turn the same arrow points down on screen: the name goes above.
            const above = render(
                station(),
                0,
                true,
                { x: 0, y: 0 },
                {
                    quarterTurns: 2,
                },
            ).get('text');

            expect(Number(below.attributes('y'))).toBeGreaterThan(0);
            expect(Number(above.attributes('y'))).toBeLessThan(0);
        });
    });
});

/**
 * Through `PlanBackdrop`, the way the scene draws it: the station's name,
 * followed from its local frame through the counter-rotation, the station's
 * translation and the plan's turn, lands directly above or below the
 * station's centre on screen, never sideways — at every quarter turn.
 */
describe('a station name in the backdrop', () => {
    const SVG_NS = 'http://www.w3.org/2000/svg';
    const origin = { x: 6000, y: 4500 };

    function backdropWith(heading: number, orientation: Orientation) {
        const svg = document.createElementNS(SVG_NS, 'svg');
        document.body.append(svg);
        const pickup = station({
            id: 'pickup-1',
            x: origin.x,
            y: origin.y,
            rotation: heading,
        });

        return mount(PlanBackdrop, {
            attachTo: svg,
            props: {
                document: {
                    ...hall.document,
                    elements: [...hall.document.elements, pickup],
                },
                showLabels: true,
                orientation,
            },
            global: { mocks: { $t: (key: string) => key } },
        });
    }

    it.each([0, 1, 2, 3] as const)(
        'keeps the name upright and centred under or over the disc at %i quarter turn(s)',
        (quarterTurns) => {
            const orientation: Orientation = { quarterTurns };
            const wrapper = backdropWith(0, orientation);
            const name = wrapper
                .findAll('text')
                .find((node) => node.text() === 'Goods pickup');

            expect(name).toBeDefined();

            const group = wrapper.get('[data-station-upright]');
            const local = apply(parseTransform(group.attributes('transform')), {
                x: Number(name?.attributes('x') ?? 0),
                y: Number(name?.attributes('y')),
            });
            const world = { x: origin.x + local.x, y: origin.y + local.y };
            const centre = rotateVector(origin, orientation);
            const label = rotateVector(world, orientation);

            // Directly above or below the centre on screen, never to the side.
            expect(label.x).toBeCloseTo(centre.x, 6);
            expect(Math.sign(label.y - centre.y)).toBe(
                labelSide(0, quarterTurns) === 'below' ? 1 : -1,
            );
        },
    );
});
