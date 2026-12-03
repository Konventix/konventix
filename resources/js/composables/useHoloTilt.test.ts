// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, h, ref } from 'vue';
import { STEER, sweepAt, useHoloTilt } from './useHoloTilt';

/**
 * The ticket's holographic sheen (#824): a custom-property mover, nothing
 * else. Reduced motion listens to nothing; a hover, a tap or a real phone
 * movement starts a sweep that keeps going and leans towards the pointer or
 * the tilt; the iOS permission is asked from a tap and a refusal is silent.
 */
function reducedMotion(on: boolean): void {
    vi.stubGlobal(
        'matchMedia',
        vi.fn().mockImplementation((query: string) => ({
            matches: on && query.includes('prefers-reduced-motion'),
            media: query,
        })),
    );
}

function mountHarness() {
    const wrapper = mount(
        defineComponent({
            setup() {
                const el = ref<HTMLElement | null>(null);
                useHoloTilt(el);

                return () => h('div', { ref: el, class: 'card' });
            },
        }),
        { attachTo: document.body },
    );
    const element = wrapper.element as HTMLElement;

    element.getBoundingClientRect = () =>
        ({ left: 100, top: 50, width: 200, height: 100 }) as DOMRect;

    return { wrapper, element };
}

/** Animation frames run by hand: `run(ms)` plays the frame queued last at that time. */
function frames() {
    let queued: FrameRequestCallback | null = null;
    const request = vi.fn((callback: FrameRequestCallback) => {
        queued = callback;

        return 1;
    });
    const cancel = vi.fn(() => {
        queued = null;
    });
    vi.stubGlobal('requestAnimationFrame', request);
    vi.stubGlobal('cancelAnimationFrame', cancel);

    return {
        request,
        cancel,
        run(ms: number): void {
            const callback = queued;
            queued = null;
            callback?.(ms);
        },
    };
}

function lit(element: HTMLElement): { x: number; y: number; a: string } {
    return {
        x: parseFloat(element.style.getPropertyValue('--holo-x')),
        y: parseFloat(element.style.getPropertyValue('--holo-y')),
        a: element.style.getPropertyValue('--holo-a'),
    };
}

function leaning(seconds: number, towards: { x: number; y: number }) {
    const light = sweepAt(seconds);

    return {
        x: +(light.x * (1 - STEER) + towards.x * STEER).toFixed(1),
        y: +(light.y * (1 - STEER) + towards.y * STEER).toFixed(1),
    };
}

afterEach(() => {
    vi.unstubAllGlobals();
    document.body.innerHTML = '';
});

describe('useHoloTilt', () => {
    it('listens to nothing under prefers-reduced-motion', () => {
        reducedMotion(true);
        const clock = frames();
        const add = vi.spyOn(window, 'addEventListener');
        const { wrapper, element } = mountHarness();
        const elementAdd = vi.spyOn(element, 'addEventListener');

        element.dispatchEvent(
            new MouseEvent('pointermove', { clientX: 150, clientY: 75 }),
        );

        expect(elementAdd).not.toHaveBeenCalled();
        expect(add).not.toHaveBeenCalledWith(
            'deviceorientation',
            expect.anything(),
        );
        expect(clock.request).not.toHaveBeenCalled();
        expect(element.style.getPropertyValue('--holo-x')).toBe('');

        wrapper.unmount();
    });

    it('rests until a hover, then sweeps on and leans towards the pointer', () => {
        reducedMotion(false);
        const clock = frames();
        const { wrapper, element } = mountHarness();

        expect(clock.request).not.toHaveBeenCalled();
        expect(element.style.getPropertyValue('--holo-x')).toBe('');

        element.dispatchEvent(
            new MouseEvent('pointermove', { clientX: 150, clientY: 75 }),
        );
        clock.run(1000);

        expect(lit(element)).toEqual({
            ...leaning(0, { x: 25, y: 25 }),
            a: '1.00',
        });

        clock.run(3000);

        expect(lit(element)).toEqual({
            ...leaning(2, { x: 25, y: 25 }),
            a: '1.00',
        });

        // The pointer leaves: the light keeps sweeping, on its own path.
        element.dispatchEvent(new MouseEvent('pointerleave'));
        clock.run(4000);
        const light = sweepAt(3);

        expect(lit(element)).toEqual({
            x: +light.x.toFixed(1),
            y: +light.y.toFixed(1),
            a: '1.00',
        });

        wrapper.unmount();

        expect(clock.cancel).toHaveBeenCalled();
    });

    it('keeps the light inside the box', () => {
        reducedMotion(false);
        const clock = frames();
        const { wrapper, element } = mountHarness();

        element.dispatchEvent(
            new MouseEvent('pointermove', { clientX: 9000, clientY: -9000 }),
        );

        for (const ms of [0, 700, 1900, 3300, 5200]) {
            clock.run(ms);
            const { x, y } = lit(element);

            expect(x).toBeGreaterThanOrEqual(0);
            expect(x).toBeLessThanOrEqual(100);
            expect(y).toBeGreaterThanOrEqual(0);
            expect(y).toBeLessThanOrEqual(100);
        }

        wrapper.unmount();
    });

    it('starts when the phone really moves, leans with the tilt and lets go on unmount', () => {
        reducedMotion(false);
        const clock = frames();
        vi.stubGlobal('DeviceOrientationEvent', class {});
        const { wrapper, element } = mountHarness();

        const held = new Event('deviceorientation');
        Object.assign(held, { gamma: 1, beta: 46 });
        window.dispatchEvent(held);

        expect(clock.request).not.toHaveBeenCalled();

        const tilted = new Event('deviceorientation');
        Object.assign(tilted, { gamma: 30, beta: 45 });
        window.dispatchEvent(tilted);
        clock.run(500);

        expect(lit(element)).toEqual({
            ...leaning(0, { x: 100, y: 50 }),
            a: '1.00',
        });

        wrapper.unmount();
        element.style.removeProperty('--holo-x');
        window.dispatchEvent(tilted);
        clock.run(900);

        expect(element.style.getPropertyValue('--holo-x')).toBe('');
    });

    it('starts on a tap, asks iOS for permission only from it, and a refusal is silent', async () => {
        reducedMotion(false);
        const clock = frames();
        const requestPermission = vi.fn().mockResolvedValue('denied');
        vi.stubGlobal(
            'DeviceOrientationEvent',
            Object.assign(class {}, { requestPermission }),
        );
        const { wrapper, element } = mountHarness();

        expect(requestPermission).not.toHaveBeenCalled();

        element.dispatchEvent(new MouseEvent('click', { bubbles: true }));
        await Promise.resolve();
        element.dispatchEvent(new MouseEvent('click', { bubbles: true }));

        expect(requestPermission).toHaveBeenCalledTimes(1);
        expect(clock.request).toHaveBeenCalledTimes(1);

        // Refused: the tilt is not listened to, the light sweeps on its own path.
        const tilt = new Event('deviceorientation');
        Object.assign(tilt, { gamma: 30, beta: 45 });
        window.dispatchEvent(tilt);
        clock.run(0);
        const light = sweepAt(0);

        expect(lit(element)).toEqual({
            x: +light.x.toFixed(1),
            y: +light.y.toFixed(1),
            a: '1.00',
        });

        wrapper.unmount();
    });
});
