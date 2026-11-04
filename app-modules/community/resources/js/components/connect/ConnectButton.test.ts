// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import type { ConnectProp } from './connect';
import ConnectButton from './ConnectButton.vue';

/** D-BDG-04: the profile's Connect button and its four member states, plus the signed-out link. */
const post = vi.fn();
const del = vi.fn();

vi.mock('@inertiajs/vue3', () => ({
    router: {
        post: (...args: unknown[]) => post(...args),
        delete: (...args: unknown[]) => del(...args),
    },
}));

const urls = {
    requestUrl: '/u/ada/connect',
    acceptUrl: '/my/contacts/c1/accept',
    declineUrl: '/my/contacts/c1/decline',
    withdrawUrl: '/my/contacts/c1/request',
    contactsUrl: '/my/contacts',
};

function render(connect: ConnectProp) {
    return mount(ConnectButton, {
        props: { connect },
        global: { mocks: { $t: (key: string) => key } },
    });
}

describe('ConnectButton', () => {
    beforeEach(() => {
        post.mockReset();
        del.mockReset();
        // The visit ends at once, so the buttons are enabled again.
        const finish = (
            _url: string,
            _data: unknown,
            options: { onFinish?: () => void },
        ) => options.onFinish?.();
        post.mockImplementation(finish);
        del.mockImplementation(finish);
    });

    it('sends the request with a POST', async () => {
        const wrapper = render({ state: 'none', ...urls });

        await wrapper.get('button').trigger('click');

        expect(post).toHaveBeenCalledTimes(1);
        expect(post.mock.calls[0]![0]).toBe('/u/ada/connect');
    });

    it('sends a signed-out viewer to the login through a plain link', () => {
        const wrapper = render({
            state: 'guest',
            loginUrl: '/u/ada/connect',
        });

        expect(wrapper.find('button').exists()).toBe(false);
        expect(wrapper.get('a').attributes('href')).toBe('/u/ada/connect');
        expect(wrapper.text()).toBe('Connect');
    });

    it('shows a pending request with a withdraw that DELETEs', async () => {
        const wrapper = render({ state: 'pending', ...urls });

        expect(wrapper.text()).toContain('Request sent');
        await wrapper.get('button').trigger('click');

        expect(del.mock.calls[0]![0]).toBe('/my/contacts/c1/request');
    });

    it('answers an incoming request with accept and decline', async () => {
        const wrapper = render({ state: 'incoming', ...urls });
        const buttons = wrapper.findAll('button');

        expect(buttons.map((b) => b.text())).toEqual(['Accept', 'Decline']);
        await buttons[0]!.trigger('click');
        await buttons[1]!.trigger('click');

        expect(post.mock.calls.map((call) => call[0])).toEqual([
            '/my/contacts/c1/accept',
            '/my/contacts/c1/decline',
        ]);
    });

    it('links a connected pair to the contact list and offers no button', () => {
        const wrapper = render({ state: 'connected', ...urls });

        expect(wrapper.find('button').exists()).toBe(false);
        expect(wrapper.get('a').attributes('href')).toBe('/my/contacts');
    });

    it('shows the server refusal under the button', async () => {
        post.mockImplementation(
            (
                _url: string,
                _data: unknown,
                options: {
                    onError: (e: Record<string, string>) => void;
                    onFinish: () => void;
                },
            ) => {
                options.onError({ connect: 'Try again later.' });
                options.onFinish();
            },
        );
        const wrapper = render({ state: 'none', ...urls });

        await wrapper.get('button').trigger('click');

        expect(wrapper.get('[role="alert"]').text()).toBe('Try again later.');
    });
});
