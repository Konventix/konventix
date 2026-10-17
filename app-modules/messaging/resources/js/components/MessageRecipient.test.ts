// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import MessageRecipient from './MessageRecipient.vue';

vi.mock('@inertiajs/vue3', () => ({
    Link: {
        props: ['href'],
        template: '<a :href="href"><slot /></a>',
    },
}));

const base = {
    recipientName: null,
    recipientUsername: null,
    recipientUrl: null,
    recipientEmail: 'gone@lan.test',
    recipientId: '01JABCDEF',
};

describe('MessageRecipient', () => {
    it('shows the account id when the recipient does not resolve', () => {
        const wrapper = mount(MessageRecipient, { props: base });

        expect(wrapper.get('[data-testid="recipient-id"]').text()).toBe(
            '01JABCDEF',
        );
        expect(wrapper.text()).toContain('gone@lan.test');
    });

    it('shows no id for an e-mail-only message', () => {
        const wrapper = mount(MessageRecipient, {
            props: { ...base, recipientId: null },
        });

        expect(wrapper.find('[data-testid="recipient-id"]').exists()).toBe(
            false,
        );
    });

    it('shows the person, not the id, when the recipient resolves', () => {
        const wrapper = mount(MessageRecipient, {
            props: {
                ...base,
                recipientName: 'Ada Lovelace',
                recipientUsername: 'countess',
                recipientUrl: '/admin/users/1/edit',
            },
        });

        expect(wrapper.find('a').attributes('href')).toBe(
            '/admin/users/1/edit',
        );
        expect(wrapper.text()).toContain('Ada Lovelace');
        expect(wrapper.text()).toContain('@countess');
        expect(wrapper.find('[data-testid="recipient-id"]').exists()).toBe(
            false,
        );
    });
});
