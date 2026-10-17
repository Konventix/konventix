// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';
import CountdownTimer from './CountdownTimer.vue';

describe('CountdownTimer', () => {
    it('is a timer that does not tick into screen readers', () => {
        const wrapper = mount(CountdownTimer, {
            props: {
                targetIso: new Date(Date.now() + 86_400_000).toISOString(),
            },
        });
        const timer = wrapper.get('[role="timer"]');
        expect(timer.attributes('aria-live')).toBeUndefined();
    });
});
