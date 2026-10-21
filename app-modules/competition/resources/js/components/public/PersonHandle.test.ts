// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import PersonHandle from './PersonHandle.vue';

/**
 * ADR-0065 on the tournament pages: a person is `@username`, linked to the
 * profile only when the server sent a link, and a neutral placeholder when
 * there is no handle. There is no real name to fall back to.
 */
vi.mock('@inertiajs/vue3', () => ({
    Link: {
        props: ['href'],
        template: '<a :href="href"><slot /></a>',
    },
}));

const global = { mocks: { $t: (key: string) => key } };

function render(person: {
    username: string | null;
    profileUrl: string | null;
}) {
    return mount(PersonHandle, { props: { person }, global });
}

describe('PersonHandle', () => {
    it('prints the handle as a link where the server sent a profile url', () => {
        const wrapper = render({ username: 'anna', profileUrl: '/u/anna' });

        expect(wrapper.find('a').attributes('href')).toBe('/u/anna');
        expect(wrapper.text()).toBe('@anna');
    });

    it('prints the handle plain without a profile url', () => {
        const wrapper = render({ username: 'anna', profileUrl: null });

        expect(wrapper.find('a').exists()).toBe(false);
        expect(wrapper.text()).toBe('@anna');
    });

    it('prints a neutral placeholder for a person without a handle', () => {
        const wrapper = render({ username: null, profileUrl: null });

        expect(wrapper.find('a').exists()).toBe(false);
        expect(wrapper.text()).toBe('Player');
    });

    it('never links a placeholder, even if a url were sent', () => {
        const wrapper = render({ username: null, profileUrl: '/u/x' });

        expect(wrapper.find('a').exists()).toBe(false);
        expect(wrapper.text()).toBe('Player');
    });
});
