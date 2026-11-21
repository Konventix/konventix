// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, h, ref } from 'vue';
import { useHoloTilt } from './useHoloTilt';

/**
 * The ticket's holographic sheen (#824): a custom-property mover, nothing
 * else. Reduced motion listens to nothing; a pointer moves the light; the
 * iOS permission is asked from a tap and a refusal is silent.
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

afterEach(() => {
    vi.unstubAllGlobals();
    document.body.innerHTML = '';
});

describe('useHoloTilt', () => {
    it('listens to nothing under prefers-reduced-motion', () => {
        reducedMotion(true);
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
        expect(element.style.getPropertyValue('--holo-x')).toBe('');

        wrapper.unmount();
    });

    it('moves the light with the pointer and rests when it leaves', () => {
        reducedMotion(false);
        const { wrapper, element } = mountHarness();

        element.dispatchEvent(
            new MouseEvent('pointermove', { clientX: 150, clientY: 75 }),
        );

        expect(element.style.getPropertyValue('--holo-x')).toBe('25.0%');
        expect(element.style.getPropertyValue('--holo-y')).toBe('25.0%');
        expect(element.style.getPropertyValue('--holo-a')).toBe('1.00');

        element.dispatchEvent(new MouseEvent('pointerleave'));

        expect(element.style.getPropertyValue('--holo-a')).toBe('0.00');

        wrapper.unmount();
    });

    it('keeps the light inside the box', () => {
        reducedMotion(false);
        const { wrapper, element } = mountHarness();

        element.dispatchEvent(
            new MouseEvent('pointermove', { clientX: 9000, clientY: -9000 }),
        );

        expect(element.style.getPropertyValue('--holo-x')).toBe('100.0%');
        expect(element.style.getPropertyValue('--holo-y')).toBe('0.0%');

        wrapper.unmount();
    });

    it('follows the tilt of the device and lets go on unmount', () => {
        reducedMotion(false);
        vi.stubGlobal('DeviceOrientationEvent', class {});
        const { wrapper, element } = mountHarness();

        const tilt = new Event('deviceorientation');
        Object.assign(tilt, { gamma: 30, beta: 45 });
        window.dispatchEvent(tilt);

        expect(element.style.getPropertyValue('--holo-x')).toBe('100.0%');
        expect(element.style.getPropertyValue('--holo-y')).toBe('35.0%');

        wrapper.unmount();
        element.style.removeProperty('--holo-x');
        window.dispatchEvent(tilt);

        expect(element.style.getPropertyValue('--holo-x')).toBe('');
    });

    it('asks iOS for permission only from a tap, and a refusal is silent', async () => {
        reducedMotion(false);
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

        const tilt = new Event('deviceorientation');
        Object.assign(tilt, { gamma: 30, beta: 45 });
        window.dispatchEvent(tilt);

        expect(element.style.getPropertyValue('--holo-x')).toBe('');

        wrapper.unmount();
    });
});
