// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import { category, element, hall } from './__fixtures__/orientationPlan';
import SeatPlanScene from './SeatPlanScene.vue';

/**
 * The scene as the public seat plan block draws it (D-RES-07): `readonly`,
 * in plan orientation. Nothing can be chosen, a place is what the state map
 * says — a blocked one unavailable, which the editor's reading of the same
 * map does not show — and the page keeps its scrolling.
 */
const global = { mocks: { $t: (key: string) => key } };

function mountScene(props: Record<string, unknown> = {}) {
    const wrapper = mount(SeatPlanScene, {
        props: {
            plan: hall,
            categories: [category],
            availability: { a1: 'free', a2: 'booked' },
            readonly: true,
            ...props,
        },
        global,
    });
    const svg = wrapper.get('svg').element as unknown as SVGSVGElement &
        Record<string, unknown>;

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

describe('SeatPlanScene readonly', () => {
    it('reads each place from the state map, with the state in its accessible name', () => {
        const wrapper = mountScene({
            availability: { a1: 'free', a2: 'unavailable' },
        });

        expect(
            wrapper.get('[data-place-id="a1"]').attributes('data-state'),
        ).toBe('free');
        expect(
            wrapper.get('[data-place-id="a2"]').attributes('data-state'),
        ).toBe('unavailable');
        expect(
            wrapper.get('[data-place-id="a1"]').attributes('aria-label'),
        ).toBe('A-1: Free');
    });

    it('shows a taken place hatched and a blocked one cross-hatched', () => {
        const wrapper = mountScene({
            availability: { a1: 'booked', a2: 'unavailable' },
        });
        const hatch = (id: string) =>
            wrapper
                .findAll(`[data-place-id="${id}"] rect`)
                .map((rect) => rect.attributes('fill'))
                .filter((fill) => fill?.startsWith('url('));

        expect(hatch('a1')).toEqual(['url(#seat-hatch)']);
        expect(hatch('a2')).toEqual(['url(#seat-blocked)']);
        expect(wrapper.find('pattern#seat-blocked').exists()).toBe(true);
    });

    it("marks the viewer's own place with the check badge", () => {
        const wrapper = mountScene({
            availability: { a1: 'mine', a2: 'free' },
        });

        expect(
            wrapper.get('[data-place-id="a1"]').attributes('data-state'),
        ).toBe('mine');
        expect(
            wrapper
                .find('[data-place-id="a1"] use[href="#seat-badge-mine"]')
                .exists(),
        ).toBe(true);
        expect(
            wrapper
                .find('[data-place-id="a2"] use[href="#seat-badge-mine"]')
                .exists(),
        ).toBe(false);
    });

    it('does not look clickable and chooses nothing on a tap', async () => {
        const wrapper = mountScene();
        const place = wrapper.get('[data-place-id="a1"]');
        const svg = wrapper.get('svg').element;

        for (const type of ['pointerdown', 'pointerup']) {
            const event = new MouseEvent(type, {
                clientX: 2100,
                clientY: 1600,
                button: 0,
                bubbles: true,
            });
            Object.defineProperty(event, 'pointerId', { value: 1 });
            svg.dispatchEvent(event);
        }

        expect(place.classes()).not.toContain('cursor-pointer');
        expect(place.classes()).not.toContain('cursor-not-allowed');
        expect(wrapper.emitted('toggle')).toBeUndefined();
        expect(wrapper.emitted('hint')).toBeUndefined();
    });

    it("announces the host's description, not the picker's instructions", () => {
        const described = mountScene({ description: 'A plan for the street' });
        const picker = mountScene({ readonly: false });

        expect(described.get('svg').attributes('aria-label')).toBe(
            'A plan for the street',
        );
        expect(picker.get('svg').attributes('aria-label')).toContain(
            'Click or tap a place',
        );
    });

    it('leaves the page its scrolling: vertical swipes and the plain wheel', async () => {
        const wrapper = mountScene();
        const wheel = (init: WheelEventInit) => {
            const event = new WheelEvent('wheel', {
                cancelable: true,
                bubbles: true,
                ...init,
            });
            wrapper.get('svg').element.dispatchEvent(event);

            return event;
        };

        expect(wrapper.get('svg').classes()).toContain('touch-pan-y');
        expect(wrapper.get('svg').classes()).not.toContain('touch-none');
        expect(wheel({ deltaY: 100 }).defaultPrevented).toBe(false);

        // Ctrl or Cmd with the wheel is zoom, as on an embedded map.
        expect(wheel({ deltaY: -100, ctrlKey: true }).defaultPrevented).toBe(
            true,
        );
        expect(wheel({ deltaY: -100, metaKey: true }).defaultPrevented).toBe(
            true,
        );
    });

    it('takes every gesture once the plan is zoomed in', async () => {
        const wrapper = mountScene();

        await wrapper.get('[aria-label="Zoom in"]').trigger('click');

        expect(wrapper.get('svg').classes()).toContain('touch-none');

        await wrapper
            .get('[aria-label="Show the whole plan"]')
            .trigger('click');

        expect(wrapper.get('svg').classes()).toContain('touch-pan-y');
    });
});

describe('SeatPlanScene without readonly (the picker and the editor)', () => {
    it('leaves a page scroll that is still running to the page, then zooms again (#820)', () => {
        const now = vi.spyOn(performance, 'now').mockReturnValue(10_000);
        const wrapper = mountScene({ readonly: false });
        const wheel = (init: WheelEventInit = {}) => {
            const event = new WheelEvent('wheel', {
                cancelable: true,
                bubbles: true,
                deltaY: 100,
                ...init,
            });
            wrapper.get('svg').element.dispatchEvent(event);

            return event;
        };

        // The page scrolled a moment ago and the pointer slid onto the plan: the wheel is the page's.
        window.dispatchEvent(new Event('scroll'));
        now.mockReturnValue(10_200);

        expect(wheel().defaultPrevented).toBe(false);
        expect(wheel({ ctrlKey: true }).defaultPrevented).toBe(true);

        // Once the page has been still for a moment, the wheel zooms the plan again.
        now.mockReturnValue(10_500);

        expect(wheel().defaultPrevented).toBe(true);

        now.mockRestore();
        wrapper.unmount();
    });

    it('still captures every gesture and prevents the wheel', () => {
        const wrapper = mountScene({ readonly: false });
        const event = new WheelEvent('wheel', {
            cancelable: true,
            bubbles: true,
            deltaY: 100,
        });
        wrapper.get('svg').element.dispatchEvent(event);

        expect(wrapper.get('svg').classes()).toContain('touch-none');
        expect(event.defaultPrevented).toBe(true);
    });

    it('keeps reading a blocked place as free when it has no claim, as the editor always did', () => {
        const wrapper = mountScene({
            readonly: false,
            availability: { a1: 'unavailable', a2: 'booked' },
        });

        expect(
            wrapper.get('[data-place-id="a1"]').attributes('data-state'),
        ).toBe('free');
        expect(
            wrapper.get('[data-place-id="a2"]').attributes('data-state'),
        ).toBe('taken');
    });

    it('stations in the document are drawn by the scene as before', () => {
        const withStation = {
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
        const wrapper = mountScene({ plan: withStation });

        expect(wrapper.find('[data-station-id="desk"]').exists()).toBe(true);
    });
});

describe('SeatPlanScene readonly names (ADR-0089)', () => {
    it('adds who is on a place to its tooltip and accessible name, and only there', () => {
        const wrapper = mountScene({
            availability: { a1: 'booked', a2: 'booked' },
            names: { a1: '@berta' },
        });

        expect(
            wrapper.get('[data-place-id="a1"]').attributes('aria-label'),
        ).toBe('A-1: Taken, @berta');
        expect(wrapper.get('[data-place-id="a1"] title').text()).toBe(
            'A-1: Taken, @berta',
        );
        expect(
            wrapper.get('[data-place-id="a2"]').attributes('aria-label'),
        ).toBe('A-2: Taken');
    });
});
