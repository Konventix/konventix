// @vitest-environment jsdom
import { flushPromises, mount } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { category, hall } from './__fixtures__/orientationPlan';
import { apply, parseTransform } from './__fixtures__/svgMatrix';
import SeatPlanScene from './SeatPlanScene.vue';
import type { Orientation, Point } from './transform';

/**
 * D-RES-02 end to end on the scene: the host's `orientation` becomes the
 * world transform and the viewBox, a tap or a drag in screen coordinates
 * still means the same place and the same pan, and a host that passes
 * nothing gets exactly the scene it always had. Every position is read back
 * from the rendered markup (`__fixtures__/svgMatrix.ts`), not from the
 * transform module under test.
 */
const global = { mocks: { $t: (key: string) => key } };
const turns = [0, 1, 2, 3] as const;

afterEach(() => {
    vi.restoreAllMocks();
});

function mountScene(
    props: Record<string, unknown> = {},
    attachTo?: HTMLElement,
) {
    const wrapper = mount(SeatPlanScene, {
        props: {
            plan: hall,
            categories: [category],
            availability: {},
            ...props,
        },
        global,
        attachTo,
    });
    const svg = wrapper.get('svg').element as unknown as SVGSVGElement &
        Record<string, unknown>;

    // jsdom has no SVG geometry: client coordinates are viewBox coordinates.
    svg.createSVGPoint = () => {
        const point = {
            x: 0,
            y: 0,
            matrixTransform: () => ({ x: point.x, y: point.y }),
        };

        return point as never;
    };
    svg.getScreenCTM = () => ({ inverse: () => ({}) }) as never;
    svg.setPointerCapture = () => undefined;
    svg.releasePointerCapture = () => undefined;

    return wrapper;
}

function worldMatrix(wrapper: ReturnType<typeof mountScene>) {
    return parseTransform(wrapper.get('svg > g').attributes('transform'));
}

/** Where a place's middle is drawn on screen, from the rendered rect and world transform. */
function placeOnScreen(
    wrapper: ReturnType<typeof mountScene>,
    id: string,
): Point {
    const rect = wrapper.get(`[data-place-id="${id}"] rect`);
    const middle = {
        x: Number(rect.attributes('x')) + Number(rect.attributes('width')) / 2,
        y: Number(rect.attributes('y')) + Number(rect.attributes('height')) / 2,
    };

    return apply(worldMatrix(wrapper), middle);
}

function pointer(
    wrapper: ReturnType<typeof mountScene>,
    type: 'pointerdown' | 'pointermove' | 'pointerup',
    at: Point,
) {
    const event = new MouseEvent(type, {
        clientX: at.x,
        clientY: at.y,
        button: 0,
        bubbles: true,
    });
    Object.defineProperty(event, 'pointerId', { value: 1 });

    return wrapper.get('svg').element.dispatchEvent(event);
}

describe('SeatPlanScene without an orientation', () => {
    it('renders the scene it always did: the page as viewBox, translate and scale, no extras', () => {
        const wrapper = mountScene();
        const svg = wrapper.get('svg');

        expect(svg.attributes('viewBox')).toBe('0 0 12000 6000');
        expect(svg.attributes('data-quarter-turns')).toBeUndefined();
        // Fit: the zone (9000 x 5000, centre 5500, 3000) at zoom 1 on a 12000 x 6000 page.
        expect(wrapper.get('svg > g').attributes('transform')).toBe(
            'translate(500 0) scale(1)',
        );
        expect(
            wrapper.findAll('button').map((b) => b.attributes('aria-label')),
        ).toEqual(['Zoom in', 'Zoom out', 'Show the whole plan']);
    });

    it('does not offer the turn buttons to a host that does not ask for them', () => {
        const wrapper = mountScene({ orientation: { quarterTurns: 2 } });

        expect(wrapper.find('[data-rotate]').exists()).toBe(false);
        // A host may still hand a view-only turn to the scene.
        expect(wrapper.get('svg').attributes('data-quarter-turns')).toBe('2');
    });
});

describe('SeatPlanScene with an orientation', () => {
    it('swaps the viewBox for a quarter turn and not for a half turn', () => {
        const viewBox = (quarterTurns: number) =>
            mountScene({ orientation: { quarterTurns } })
                .get('svg')
                .attributes('viewBox');

        expect(viewBox(0)).toBe('0 0 12000 6000');
        expect(viewBox(1)).toBe('0 0 6000 12000');
        expect(viewBox(2)).toBe('0 0 12000 6000');
        expect(viewBox(3)).toBe('0 0 6000 12000');
    });

    it('opens fitted for every turn: the content centre sits on the viewBox centre and the zone fits', () => {
        for (const quarterTurns of turns) {
            const wrapper = mountScene({ orientation: { quarterTurns } });
            const viewBox = wrapper
                .get('svg')
                .attributes('viewBox')!
                .split(' ')
                .map(Number);
            const m = worldMatrix(wrapper);
            const zone = [
                { x: 1000, y: 500 },
                { x: 10000, y: 500 },
                { x: 10000, y: 5500 },
                { x: 1000, y: 5500 },
            ].map((corner) => apply(m, corner));
            const xs = zone.map((p) => p.x);
            const ys = zone.map((p) => p.y);

            expect((Math.min(...xs) + Math.max(...xs)) / 2).toBeCloseTo(
                viewBox[2] / 2,
            );
            expect((Math.min(...ys) + Math.max(...ys)) / 2).toBeCloseTo(
                viewBox[3] / 2,
            );
            expect(Math.min(...xs)).toBeGreaterThanOrEqual(0);
            expect(Math.max(...xs)).toBeLessThanOrEqual(viewBox[2]);
            expect(Math.min(...ys)).toBeGreaterThanOrEqual(0);
            expect(Math.max(...ys)).toBeLessThanOrEqual(viewBox[3]);
        }
    });

    it('turns the plan clockwise: a place right of another is drawn below it after a quarter turn', () => {
        const wrapper = mountScene({ orientation: { quarterTurns: 1 } });
        const a1 = placeOnScreen(wrapper, 'a1');
        const a2 = placeOnScreen(wrapper, 'a2');

        expect(a2.x).toBeCloseTo(a1.x);
        expect(a2.y).toBeGreaterThan(a1.y);
    });

    it('turns the plan half way: left and right swap', () => {
        const wrapper = mountScene({ orientation: { quarterTurns: 2 } });

        expect(placeOnScreen(wrapper, 'a2').x).toBeLessThan(
            placeOnScreen(wrapper, 'a1').x,
        );
    });
});

describe('SeatPlanScene hit testing under an orientation', () => {
    it('toggles the place that is drawn under the finger, for every turn', () => {
        for (const quarterTurns of turns) {
            const wrapper = mountScene({ orientation: { quarterTurns } });

            for (const id of ['a1', 'a2']) {
                const at = placeOnScreen(wrapper, id);

                pointer(wrapper, 'pointerdown', at);
                pointer(wrapper, 'pointerup', at);

                const toggles = wrapper.emitted('toggle') ?? [];

                expect(toggles.at(-1)).toEqual([id]);
            }
        }
    });

    it('ignores a tap on the bare floor, for every turn', () => {
        for (const quarterTurns of turns) {
            const wrapper = mountScene({ orientation: { quarterTurns } });
            // The note's corner of the hall, nowhere near a place.
            const floor = apply(worldMatrix(wrapper), { x: 9500, y: 5000 });

            pointer(wrapper, 'pointerdown', floor);
            pointer(wrapper, 'pointerup', floor);

            expect(wrapper.emitted('toggle')).toBeUndefined();
        }
    });
});

describe('SeatPlanScene pan under an orientation', () => {
    it('moves the plan with the finger, whichever way it is turned', async () => {
        for (const quarterTurns of turns) {
            const wrapper = mountScene({ orientation: { quarterTurns } });
            const before = placeOnScreen(wrapper, 'a1');
            const down = { x: 1000, y: 1000 };

            pointer(wrapper, 'pointerdown', down);
            pointer(wrapper, 'pointermove', { x: 1060, y: 970 });
            await new Promise((resolve) =>
                requestAnimationFrame(() => resolve(null)),
            );
            await flushPromises();
            pointer(wrapper, 'pointerup', { x: 1060, y: 970 });
            await flushPromises();

            const after = placeOnScreen(wrapper, 'a1');

            // The viewBox unit is the finger's unit: the content follows 1:1 at zoom 1.
            expect(after.x - before.x).toBeCloseTo(60);
            expect(after.y - before.y).toBeCloseTo(-30);
        }
    });
});

describe('SeatPlanScene turn buttons', () => {
    it('turns the view by itself when the host binds nothing, and announces it', async () => {
        const wrapper = mountScene({ rotatable: true });

        await wrapper.get('[data-rotate="right"]').trigger('click');
        expect(wrapper.get('svg').attributes('data-quarter-turns')).toBe('1');
        expect(wrapper.get('svg').attributes('viewBox')).toBe('0 0 6000 12000');
        expect(wrapper.get('[role="status"]').text()).toBe(
            'View rotated by 90° clockwise',
        );

        await wrapper.get('[data-rotate="right"]').trigger('click');
        expect(wrapper.get('[role="status"]').text()).toBe(
            'View rotated by 180°',
        );

        await wrapper.get('[data-rotate="left"]').trigger('click');
        await wrapper.get('[data-rotate="left"]').trigger('click');
        expect(
            wrapper.get('svg').attributes('data-quarter-turns'),
        ).toBeUndefined();

        await wrapper.get('[data-rotate="left"]').trigger('click');
        expect(wrapper.get('svg').attributes('data-quarter-turns')).toBe('3');

        await wrapper.get('[data-rotate="reset"]').trigger('click');
        expect(
            wrapper.get('svg').attributes('data-quarter-turns'),
        ).toBeUndefined();
        expect(wrapper.get('[role="status"]').text()).toBe(
            'View in plan orientation',
        );
    });

    it('reports the new orientation to a host that owns it, and shows what the host hands back', async () => {
        const wrapper = mountScene({
            rotatable: true,
            orientation: { quarterTurns: 0 },
            'onUpdate:orientation': (value: Orientation) =>
                wrapper.setProps({ orientation: value }),
        });

        await wrapper.get('[data-rotate="left"]').trigger('click');

        expect(wrapper.emitted('update:orientation')).toEqual([
            [{ quarterTurns: 3 }],
        ]);
        expect(wrapper.get('svg').attributes('data-quarter-turns')).toBe('3');
    });

    it('keeps the pan and the zoom across a turn', async () => {
        const wrapper = mountScene({ rotatable: true });
        const zoom = (m: ReturnType<typeof worldMatrix>) =>
            Math.hypot(m.a, m.b);
        const before = worldMatrix(wrapper);

        await wrapper.get('[data-rotate="right"]').trigger('click');
        await wrapper.get('[data-rotate="right"]').trigger('click');

        // Half a turn: the same scale, the plan point at the centre unchanged.
        const after = worldMatrix(wrapper);

        expect(zoom(after)).toBeCloseTo(zoom(before));
        expect(apply(after, { x: 5500, y: 3000 })).toEqual({
            x: 6000,
            y: 3000,
        });
    });
});
