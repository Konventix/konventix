// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';

vi.mock('laravel-vue-i18n', () => ({ trans: (key: string) => key }));

import SupportFormHint from './SupportFormHint.vue';

describe('SupportFormHint', () => {
    it('renders no link while not visible', () => {
        const wrapper = mount(SupportFormHint, {
            props: { visible: false, href: '/help' },
        });

        expect(wrapper.find('a').exists()).toBe(false);
    });

    it('renders one link to the help page when visible', () => {
        const wrapper = mount(SupportFormHint, {
            props: { visible: true, href: '/help' },
        });

        const links = wrapper.findAll('a');

        expect(links).toHaveLength(1);
        expect(links[0].attributes('href')).toBe('/help');
        expect(links[0].text()).toBe('Open the help');
    });
});
