// @vitest-environment jsdom
import type { VueWrapper } from '@vue/test-utils';
import { flushPromises, mount } from '@vue/test-utils';
import { afterEach, describe, expect, it } from 'vitest';
import { category, hall } from './__fixtures__/orientationPlan';
import { apply, parseTransform } from './__fixtures__/svgMatrix';
import SeatPlanScene from './SeatPlanScene.vue';
import type { Point } from './transform';

/**
 * The scene as the public seat plan block draws it with the seat card
 * (D-RES-16, ADR-0093): `readonly` and `inspectable`. A tap — or Enter or Space
 * on a focused place — asks the host to open its card and chooses nothing; the
 * places are reachable by keyboard with one tab stop and the arrow keys; and a
 * scene that is not `inspectable` keeps doing exactly what it did.
 */
const global = { mocks: { $t: (key: string) => key } };

type Scene = VueWrapper;

let mounted: Scene[] = [];

afterEach(() => {
    mounted.forEach((wrapper) => wrapper.unmount());
    mounted = [];
    document.body.innerHTML = '';
});

function mountScene(props: Record<string, unknown> = {}): Scene {
    const wrapper = mount(SeatPlanScene, {
        props: {
            plan: hall,
            categories: [category],
            availability: { a1: 'free', a2: 'booked' },
            readonly: true,
            inspectable: true,
            ...props,
        },
        global,
        attachTo: document.body,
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
    mounted.push(wrapper);

    return wrapper;
}

function placeOnScreen(wrapper: Scene, id: string): Point {
    const rect = wrapper.get(`[data-place-id="${id}"] rect`);
    const middle = {
        x: Number(rect.attributes('x')) + Number(rect.attributes('width')) / 2,
        y: Number(rect.attributes('y')) + Number(rect.attributes('height')) / 2,
    };

    return apply(
        parseTransform(wrapper.get('svg > g').attributes('transform')),
        middle,
    );
}

function tap(wrapper: Scene, at: Point) {
    for (const type of ['pointerdown', 'pointerup']) {
        const event = new MouseEvent(type, {
            clientX: at.x,
            clientY: at.y,
            button: 0,
            bubbles: true,
        });
        Object.defineProperty(event, 'pointerId', { value: 1 });
        wrapper.get('svg').element.dispatchEvent(event);
    }
}

function press(
    wrapper: Scene,
    id: string,
    key: string,
    init: KeyboardEventInit = {},
) {
    const event = new KeyboardEvent('keydown', {
        key,
        bubbles: true,
        cancelable: true,
        ...init,
    });
    wrapper.get(`[data-place-id="${id}"]`).element.dispatchEvent(event);

    return event;
}

const tabStops = (wrapper: Scene) =>
    wrapper
        .findAll('[data-place-id]')
        .filter((place) => place.attributes('tabindex') === '0')
        .map((place) => place.attributes('data-place-id'));

describe('SeatPlanScene inspectable: a tap', () => {
    it("asks the host for the place's card, with the element to anchor it to, and chooses nothing", () => {
        const wrapper = mountScene();

        tap(wrapper, placeOnScreen(wrapper, 'a2'));

        const inspected = wrapper.emitted('inspect') ?? [];

        expect(inspected).toHaveLength(1);
        expect(inspected[0][0]).toBe('a2');
        expect(inspected[0][1]).toBe(
            wrapper.get('[data-place-id="a2"]').element,
        );
        expect(wrapper.emitted('toggle')).toBeUndefined();
        expect(wrapper.emitted('hint')).toBeUndefined();
    });

    it('says nothing for a tap on the bare floor', () => {
        const wrapper = mountScene();
        const floor = apply(
            parseTransform(wrapper.get('svg > g').attributes('transform')),
            { x: 9500, y: 5000 },
        );

        tap(wrapper, floor);

        expect(wrapper.emitted('inspect')).toBeUndefined();
    });

    it('makes the places look clickable, and only then', () => {
        expect(mountScene().get('[data-place-id="a1"]').classes()).toContain(
            'cursor-pointer',
        );
        expect(
            mountScene({ inspectable: false })
                .get('[data-place-id="a1"]')
                .classes(),
        ).not.toContain('cursor-pointer');
    });

    it('is a scene that does nothing when it is not inspectable, as before', () => {
        const wrapper = mountScene({ inspectable: false });

        tap(wrapper, placeOnScreen(wrapper, 'a1'));

        expect(wrapper.emitted('inspect')).toBeUndefined();
        expect(wrapper.get('svg').attributes('role')).toBe('img');
        expect(
            wrapper.get('[data-place-id="a1"]').attributes(),
        ).not.toHaveProperty('tabindex');
        expect(
            wrapper.get('[data-place-id="a1"]').attributes(),
        ).not.toHaveProperty('role');
    });
});

describe('SeatPlanScene inspectable: the keyboard', () => {
    it('holds buttons, so the image is a group, and puts one place in the tab order', () => {
        const wrapper = mountScene();

        expect(wrapper.get('svg').attributes('role')).toBe('group');
        expect(
            wrapper
                .findAll('[data-place-id]')
                .map((place) => place.attributes('role')),
        ).toEqual(['button', 'button']);
        expect(
            wrapper.get('[data-place-id="a1"]').attributes('aria-haspopup'),
        ).toBe('dialog');
        expect(tabStops(wrapper)).toEqual(['a1']);
        expect(wrapper.get('[data-place-id="a2"]').attributes('tabindex')).toBe(
            '-1',
        );
    });

    it('opens the card with Enter or Space on a focused place, and leaves other keys and modified keys alone', () => {
        const wrapper = mountScene();

        expect(press(wrapper, 'a2', 'Enter').defaultPrevented).toBe(true);
        press(wrapper, 'a1', ' ');
        press(wrapper, 'a1', 'Enter', { ctrlKey: true });
        press(wrapper, 'a1', 'a');

        const inspected = wrapper.emitted('inspect') ?? [];

        expect(inspected.map(([id]) => id)).toEqual(['a2', 'a1']);
        expect(inspected[0][1]).toBe(
            wrapper.get('[data-place-id="a2"]').element,
        );
    });

    it('moves the tab stop and the focus with the arrow keys, and stays at the edge of the row', async () => {
        const wrapper = mountScene();
        (wrapper.get('[data-place-id="a1"]').element as SVGElement).focus();
        await flushPromises();

        // a2 is to the right of a1 in the fixture hall.
        expect(press(wrapper, 'a1', 'ArrowRight').defaultPrevented).toBe(true);
        await flushPromises();

        expect(document.activeElement).toBe(
            wrapper.get('[data-place-id="a2"]').element,
        );
        expect(tabStops(wrapper)).toEqual(['a2']);

        // Nothing further right: the focus stays, and the page does not scroll.
        expect(press(wrapper, 'a2', 'ArrowRight').defaultPrevented).toBe(true);
        await flushPromises();
        expect(tabStops(wrapper)).toEqual(['a2']);

        press(wrapper, 'a2', 'ArrowLeft');
        await flushPromises();
        expect(document.activeElement).toBe(
            wrapper.get('[data-place-id="a1"]').element,
        );
    });

    it('goes to the first and the last place with Home and End', async () => {
        const wrapper = mountScene();

        press(wrapper, 'a1', 'End');
        await flushPromises();
        expect(tabStops(wrapper)).toEqual(['a2']);

        press(wrapper, 'a2', 'Home');
        await flushPromises();
        expect(tabStops(wrapper)).toEqual(['a1']);
    });

    it('falls back to the first place when the one that had the stop leaves the plan', async () => {
        const wrapper = mountScene();

        press(wrapper, 'a1', 'End');
        await flushPromises();
        expect(tabStops(wrapper)).toEqual(['a2']);

        await wrapper.setProps({
            plan: {
                ...hall,
                document: {
                    ...hall.document,
                    elements: hall.document.elements.filter(
                        (e) => e.id !== 'a2',
                    ),
                },
            },
        });

        expect(tabStops(wrapper)).toEqual(['a1']);
    });

    it('does nothing with a key when it is not inspectable', () => {
        const wrapper = mountScene({ inspectable: false });

        expect(press(wrapper, 'a1', 'Enter').defaultPrevented).toBe(false);
        expect(wrapper.emitted('inspect')).toBeUndefined();
    });

    it('rings a place the keyboard focused and not one a pointer did', async () => {
        const wrapper = mountScene();
        const place = wrapper.get('[data-place-id="a1"]').element as SVGElement;
        let focusVisible = true;
        place.matches = ((selector: string) =>
            selector === ':focus-visible' ? focusVisible : false) as never;

        place.focus();
        await flushPromises();
        expect(wrapper.find('[data-focus-ring]').exists()).toBe(true);

        place.blur();
        await flushPromises();
        expect(wrapper.find('[data-focus-ring]').exists()).toBe(false);

        focusVisible = false;
        place.focus();
        await flushPromises();
        expect(wrapper.find('[data-focus-ring]').exists()).toBe(false);
    });
});
