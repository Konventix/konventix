// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { nextTick } from 'vue';
import CountdownTimer from './CountdownTimer.vue';

const NOW = new Date('2026-11-01T12:00:00Z');

function targetIn(seconds: number): string {
    return new Date(NOW.getTime() + seconds * 1000).toISOString();
}

describe('CountdownTimer', () => {
    beforeEach(() => {
        vi.useFakeTimers();
        vi.setSystemTime(NOW);
    });

    afterEach(() => {
        vi.useRealTimers();
    });

    it('is a timer that does not tick into screen readers', () => {
        const wrapper = mount(CountdownTimer, {
            props: { targetIso: targetIn(86_400) },
        });
        const timer = wrapper.get('[role="timer"]');
        expect(timer.attributes('aria-live')).toBeUndefined();
    });

    it('counts the days, hours, minutes and seconds to the target', () => {
        // 1 day, 1 hour, 1 minute and 1 second.
        const wrapper = mount(CountdownTimer, {
            props: { targetIso: targetIn(90_061) },
        });

        expect(
            wrapper
                .get('[role="timer"]')
                .findAll('.tabular-nums')
                .map((cell) => cell.text()),
        ).toEqual(['01', '01', '01', '01']);
    });

    it('swaps to the finished slot when the target passes, announced as a status', async () => {
        const wrapper = mount(CountdownTimer, {
            props: { targetIso: targetIn(2) },
            slots: { finished: '<p class="after">Signup closed</p>' },
        });

        expect(wrapper.find('[role="timer"]').exists()).toBe(true);
        expect(wrapper.find('.after').exists()).toBe(false);
        // The live region is there before it has anything to say.
        expect(wrapper.get('[role="status"]').text()).toBe('');

        vi.advanceTimersByTime(3_000);
        await nextTick();

        expect(wrapper.find('[role="timer"]').exists()).toBe(false);
        expect(wrapper.get('[role="status"]').text()).toBe('Signup closed');
    });

    it('shows the finished slot at once for a target that has already passed', () => {
        const wrapper = mount(CountdownTimer, {
            props: { targetIso: targetIn(-60) },
            slots: { finished: '<p class="after">Signup closed</p>' },
        });

        expect(wrapper.find('[role="timer"]').exists()).toBe(false);
        expect(wrapper.get('.after').text()).toBe('Signup closed');
    });

    it('keeps four zeros after the target when nobody fills the finished slot', async () => {
        const wrapper = mount(CountdownTimer, {
            props: { targetIso: targetIn(1) },
        });

        vi.advanceTimersByTime(5_000);
        await nextTick();

        const timer = wrapper.get('[role="timer"]');
        expect(
            timer.findAll('.tabular-nums').map((cell) => cell.text()),
        ).toEqual(['00', '00', '00', '00']);
        expect(wrapper.find('[role="status"]').exists()).toBe(false);
    });
});
