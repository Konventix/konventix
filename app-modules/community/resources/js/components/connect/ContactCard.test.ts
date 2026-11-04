// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import ContactCard from './ContactCard.vue';

/** D-BDG-05: a contact shows the handles the connection unlocks, and removing is one DELETE. */
const post = vi.fn();
const del = vi.fn();

vi.mock('@inertiajs/vue3', () => ({
    router: {
        post: (...args: unknown[]) => post(...args),
        delete: (...args: unknown[]) => del(...args),
    },
}));

const contact = {
    id: 'c1',
    username: 'ada',
    displayName: 'Ada Lovelace',
    avatarUrl: null,
    profileUrl: '/u/ada',
    tagline: null,
    socialLinks: { steam: 'ada-steam', discord: 'ada#1', mastodon: 'ignored' },
};

function render(props: Record<string, unknown> = {}) {
    return mount(ContactCard, {
        props: { contact, ...props },
        global: { mocks: { $t: (key: string) => key } },
    });
}

describe('ContactCard', () => {
    beforeEach(() => {
        post.mockReset();
        del.mockReset();
    });

    it('links the profile and prints the known social handles', () => {
        const wrapper = render();

        expect(wrapper.get('a').attributes('href')).toBe('/u/ada');
        expect(wrapper.text()).toContain('@ada');
        // Steam opens a page, a Discord name is plain text, an unknown key is not shown.
        expect(wrapper.findAll('a').map((a) => a.attributes('href'))).toContain(
            'https://steamcommunity.com/id/ada-steam',
        );
        expect(wrapper.text()).toContain('ada#1');
        expect(wrapper.text()).not.toContain('ignored');
    });

    it('removes the contact with a DELETE and blocks with a POST', async () => {
        const wrapper = render({
            removeUrl: '/my/contacts/c1',
            blockUrl: '/my/contacts/c1/block',
        });
        const buttons = wrapper.findAll('button');

        expect(buttons.map((b) => b.text())).toEqual(['Remove', 'Block']);
        await buttons[0]!.trigger('click');
        await buttons[1]!.trigger('click');

        expect(del.mock.calls[0]![0]).toBe('/my/contacts/c1');
        expect(post.mock.calls[0]![0]).toBe('/my/contacts/c1/block');
    });

    it('answers an incoming request on the card', () => {
        const wrapper = render({
            acceptUrl: '/a',
            declineUrl: '/d',
            blockUrl: '/b',
        });

        expect(wrapper.findAll('button').map((b) => b.text())).toEqual([
            'Accept',
            'Decline',
            'Block',
        ]);
    });
});
