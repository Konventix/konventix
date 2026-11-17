// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import { personLabel } from '@/lib/personLabel';
import PersonName from './PersonName.vue';

vi.mock('@inertiajs/vue3', () => ({
    Link: {
        props: ['href'],
        template: '<a :href="href"><slot /></a>',
    },
}));

describe('PersonName', () => {
    it('shows the name and the username, linked where an href is given', () => {
        const wrapper = mount(PersonName, {
            props: { name: 'Ada Lovelace', username: 'countess', href: '/u/1' },
        });

        expect(wrapper.get('a').attributes('href')).toBe('/u/1');
        expect(wrapper.get('[data-testid="person-name"]').text()).toBe(
            'Ada Lovelace',
        );
        expect(wrapper.get('[data-testid="person-username"]').text()).toBe(
            '@countess',
        );
    });

    it('shows plain text where the viewer may not open the account', () => {
        const wrapper = mount(PersonName, {
            props: { name: 'Ada Lovelace', username: 'countess' },
        });

        expect(wrapper.find('a').exists()).toBe(false);
        expect(wrapper.text()).toContain('Ada Lovelace');
    });

    it('shows nothing extra when there is no username', () => {
        const wrapper = mount(PersonName, { props: { name: 'Ada Lovelace' } });

        expect(wrapper.find('[data-testid="person-username"]').exists()).toBe(
            false,
        );
    });

    it('falls back to the username, then to the fallback text', () => {
        expect(
            mount(PersonName, { props: { username: 'countess' } }).text(),
        ).toBe('@countess');
        expect(
            mount(PersonName, {
                props: { fallback: 'Deleted account' },
            }).text(),
        ).toBe('Deleted account');
    });
});

describe('personLabel', () => {
    it('joins name and handle and skips what is missing', () => {
        expect(personLabel('Ada', 'countess')).toBe('Ada @countess');
        expect(personLabel('Ada', null)).toBe('Ada');
        expect(personLabel(null, 'countess')).toBe('@countess');
    });
});
