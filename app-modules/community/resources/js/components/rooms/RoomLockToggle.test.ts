// @vitest-environment jsdom
import { flushPromises, mount } from '@vue/test-utils';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { RoomDeskActions } from './deskActions';
import RoomLockToggle from './RoomLockToggle.vue';

/** Spec A7.2, D-COM-08: lock and unlock from the desk, with the verb the state calls for. */
const fetchMock = vi.fn<typeof fetch>();

const actions: RoomDeskActions = {
    remove: (id) => `/lines/${id}`,
    mute: (id) => `/mutes/${id}`,
    lock: '/admin/rooms/match/m-1/lock',
    unlock: '/admin/rooms/match/m-1/unlock',
};

function render(locked: boolean) {
    return mount(RoomLockToggle, {
        props: { locked, actions },
        global: { mocks: { $t: (key: string) => key } },
    });
}

describe('RoomLockToggle', () => {
    beforeEach(() => {
        vi.stubGlobal('fetch', fetchMock);
        fetchMock.mockReset();
        fetchMock.mockResolvedValue({
            ok: true,
            status: 204,
            json: () => Promise.resolve(null),
        } as unknown as Response);
    });

    afterEach(() => {
        vi.unstubAllGlobals();
    });

    it('locks an open room with a POST and tells the panel', async () => {
        const wrapper = render(false);

        expect(wrapper.text()).toBe('Lock chat');
        await wrapper.get('button').trigger('click');
        await flushPromises();

        expect(fetchMock.mock.calls[0]![0]).toBe('/admin/rooms/match/m-1/lock');
        expect(fetchMock.mock.calls[0]![1]?.method).toBe('post');
        expect(wrapper.emitted('changed')).toHaveLength(1);
    });

    it('unlocks a locked room with a DELETE', async () => {
        const wrapper = render(true);

        expect(wrapper.text()).toBe('Unlock chat');
        await wrapper.get('button').trigger('click');
        await flushPromises();

        expect(fetchMock.mock.calls[0]![0]).toBe(
            '/admin/rooms/match/m-1/unlock',
        );
        expect(fetchMock.mock.calls[0]![1]?.method).toBe('delete');
    });

    it('shows a refusal and does not report a change', async () => {
        fetchMock.mockResolvedValue({
            ok: false,
            status: 403,
            json: () => Promise.resolve({ message: 'Not allowed.' }),
        } as unknown as Response);
        const wrapper = render(false);

        await wrapper.get('button').trigger('click');
        await flushPromises();

        expect(wrapper.get('[role="alert"]').text()).toBe('Not allowed.');
        expect(wrapper.emitted('changed')).toBeUndefined();
    });

    it('says so when the server cannot be reached', async () => {
        fetchMock.mockRejectedValue(new TypeError('Failed to fetch'));
        const wrapper = render(false);

        await wrapper.get('button').trigger('click');
        await flushPromises();

        expect(wrapper.get('[role="alert"]').text()).toBe(
            'The server could not be reached. Try again.',
        );
        expect(wrapper.emitted('changed')).toBeUndefined();
        expect(wrapper.get('button').attributes('disabled')).toBeUndefined();
    });
});
