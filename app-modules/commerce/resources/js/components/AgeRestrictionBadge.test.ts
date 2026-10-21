// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import AgeRestrictionBadge from './AgeRestrictionBadge.vue';

vi.mock('laravel-vue-i18n', () => ({
    trans: (key: string) => key,
}));

describe('AgeRestrictionBadge', () => {
    it('renders nothing for an unrestricted product', () => {
        const wrapper = mount(AgeRestrictionBadge, {
            props: { restriction: 'none' },
        });

        expect(wrapper.find('[data-test="age-restriction"]').exists()).toBe(
            false,
        );
    });

    it('renders nothing when the restriction is absent', () => {
        const wrapper = mount(AgeRestrictionBadge, {
            props: { restriction: null },
        });

        expect(wrapper.find('[data-test="age-restriction"]').exists()).toBe(
            false,
        );
    });

    it.each([
        ['16', '16+', 'From 16 years'],
        ['18', '18+', 'From 18 years'],
    ] as const)(
        'marks %s as %s and says it in words for assistive technology',
        (restriction, visible, words) => {
            const wrapper = mount(AgeRestrictionBadge, {
                props: { restriction },
            });
            const badge = wrapper.find('[data-test="age-restriction"]');

            expect(badge.text()).toContain(visible);
            expect(badge.find('.sr-only').text()).toBe(words);
            expect(badge.attributes('title')).toBe(words);
        },
    );
});
