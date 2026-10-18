// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, h, nextTick, ref } from 'vue';
import type { Ref } from 'vue';
import { usePollWhileVisible } from './usePollWhileVisible';

/**
 * The dashboard's live refresh (#503): a tick per interval while enabled
 * and visible, paused in a background tab, caught up on return.
 */
let visibility: DocumentVisibilityState = 'visible';

function setVisibility(state: DocumentVisibilityState): void {
    visibility = state;
    document.dispatchEvent(new Event('visibilitychange'));
}

function harness(enabled: Ref<boolean>) {
    const tick = vi.fn();
    const wrapper = mount(
        defineComponent({
            setup() {
                usePollWhileVisible(60_000, tick, enabled);

                return () => h('span');
            },
        }),
    );

    return { tick, wrapper };
}

describe('usePollWhileVisible', () => {
    beforeEach(() => {
        vi.useFakeTimers();
        visibility = 'visible';
        Object.defineProperty(document, 'visibilityState', {
            configurable: true,
            get: () => visibility,
        });
    });

    afterEach(() => {
        vi.useRealTimers();
    });

    it('ticks once per interval while enabled and visible', () => {
        const { tick } = harness(ref(true));

        expect(tick).not.toHaveBeenCalled();
        vi.advanceTimersByTime(60_000);
        expect(tick).toHaveBeenCalledTimes(1);
        vi.advanceTimersByTime(120_000);
        expect(tick).toHaveBeenCalledTimes(3);
    });

    it('pauses in a hidden tab and catches up once on return', () => {
        const { tick } = harness(ref(true));

        setVisibility('hidden');
        vi.advanceTimersByTime(180_000);
        expect(tick).not.toHaveBeenCalled();

        setVisibility('visible');
        expect(tick).toHaveBeenCalledTimes(1);
        vi.advanceTimersByTime(60_000);
        expect(tick).toHaveBeenCalledTimes(2);
    });

    it('starts and stops with the enabled flag, and stops for good on unmount', async () => {
        const enabled = ref(false);
        const { tick, wrapper } = harness(enabled);

        vi.advanceTimersByTime(120_000);
        expect(tick).not.toHaveBeenCalled();

        enabled.value = true;
        await nextTick();
        vi.advanceTimersByTime(60_000);
        expect(tick).toHaveBeenCalledTimes(1);

        enabled.value = false;
        await nextTick();
        vi.advanceTimersByTime(120_000);
        expect(tick).toHaveBeenCalledTimes(1);

        enabled.value = true;
        await nextTick();
        wrapper.unmount();
        vi.advanceTimersByTime(120_000);
        setVisibility('visible');
        expect(tick).toHaveBeenCalledTimes(1);
    });
});
