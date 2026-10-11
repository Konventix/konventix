// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, h } from 'vue';
import { formatCountdown, useCountdown } from './useCountdown';

/**
 * #182 (WCAG 2.2.1): the cart hold's countdown. Fake timers drive the clock;
 * the harness mounts the composable the way a page does.
 */
const NOW = new Date('2026-10-11T12:00:00Z');

function harness(expiresAt: string | null, onWarning = vi.fn()) {
    let countdown!: ReturnType<typeof useCountdown>;
    const wrapper = mount(
        defineComponent({
            setup() {
                countdown = useCountdown(() => expiresAt, { onWarning });

                return () => h('span', countdown.display.value);
            },
        }),
    );

    return { wrapper, onWarning, get: () => countdown };
}

const inSeconds = (seconds: number): string =>
    new Date(NOW.getTime() + seconds * 1000).toISOString();

describe('useCountdown', () => {
    beforeEach(() => {
        vi.useFakeTimers();
        vi.setSystemTime(NOW);
    });

    afterEach(() => {
        vi.useRealTimers();
    });

    it('formats m:ss', () => {
        expect(formatCountdown(0)).toBe('0:00');
        expect(formatCountdown(65)).toBe('1:05');
        expect(formatCountdown(1200)).toBe('20:00');
        expect(formatCountdown(-3)).toBe('0:00');
    });

    it('starts on mount and ticks down once a second', async () => {
        const { wrapper, get } = harness(inSeconds(600));

        expect(get().display.value).toBe('10:00');

        await vi.advanceTimersByTimeAsync(5000);

        expect(get().display.value).toBe('9:55');
        expect(wrapper.text()).toBe('9:55');
    });

    it('warns exactly once when two minutes remain', async () => {
        const { onWarning, get } = harness(inSeconds(130));

        expect(get().warning.value).toBe(false);

        await vi.advanceTimersByTimeAsync(10_000);

        expect(get().warning.value).toBe(true);
        expect(onWarning).toHaveBeenCalledTimes(1);

        await vi.advanceTimersByTimeAsync(60_000);

        expect(get().warning.value).toBe(true);
        expect(onWarning).toHaveBeenCalledTimes(1);
    });

    it('expires, stops warning and stops ticking', async () => {
        const { get } = harness(inSeconds(3));

        expect(get().expired.value).toBe(false);

        await vi.advanceTimersByTimeAsync(3000);

        expect(get().expired.value).toBe(true);
        expect(get().warning.value).toBe(false);
        expect(get().display.value).toBe('0:00');
        expect(vi.getTimerCount()).toBe(0);
    });

    it('stays idle without a deadline', async () => {
        const { get } = harness(null);

        await vi.advanceTimersByTimeAsync(5000);

        expect(get().remainingSeconds.value).toBeNull();
        expect(get().display.value).toBe('--:--');
        expect(get().expired.value).toBe(false);
    });

    it('clears its timer when unmounted', () => {
        const { wrapper } = harness(inSeconds(600));

        wrapper.unmount();

        expect(vi.getTimerCount()).toBe(0);
    });
});
