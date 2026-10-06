// @vitest-environment jsdom
import { flushPromises, mount } from '@vue/test-utils';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { RoomDeskActions } from './deskActions';
import RoomLineModeration from './RoomLineModeration.vue';

/**
 * Spec A7.2/A7.3: the desk removes a line with a reason or mutes its author
 * with a reason and minutes, through Community's console routes. A refusal
 * is shown under the form and nothing is reported changed.
 */
const fetchMock = vi.fn<typeof fetch>();

const actions: RoomDeskActions = {
    remove: (id) => `/admin/rooms/match/m-1/lines/${id}`,
    mute: (id) => `/admin/rooms/match/m-1/mutes/${id}`,
    lock: '/admin/rooms/match/m-1/lock',
    unlock: '/admin/rooms/match/m-1/lock',
};

function render(authorUserId: string | null = 'u-2') {
    return mount(RoomLineModeration, {
        props: {
            line: { id: 'line-1', authorUserId },
            authorName: 'Bob',
            actions,
        },
        global: {
            mocks: {
                $t: (key: string, replace: Record<string, string> = {}) =>
                    Object.entries(replace).reduce(
                        (text, [name, value]) =>
                            text.replace(`:${name}`, value),
                        key,
                    ),
            },
        },
    });
}

function answer(status: number, body: unknown = null): Response {
    return {
        ok: status < 400,
        status,
        json: () => Promise.resolve(body),
    } as unknown as Response;
}

async function open(wrapper: ReturnType<typeof render>, label: string) {
    await wrapper
        .findAll('button')
        .find((button) => button.text() === label)!
        .trigger('click');
}

describe('RoomLineModeration', () => {
    beforeEach(() => {
        vi.stubGlobal('fetch', fetchMock);
        fetchMock.mockReset();
    });

    afterEach(() => {
        vi.unstubAllGlobals();
    });

    it('removes a line with the reason, then tells the wall', async () => {
        fetchMock.mockResolvedValue(answer(204));
        const wrapper = render();

        await open(wrapper, 'Remove line');
        await wrapper.get('input').setValue('Spam');
        await wrapper.get('form').trigger('submit');
        await flushPromises();

        const [url, init] = fetchMock.mock.calls[0]!;
        expect(url).toBe('/admin/rooms/match/m-1/lines/line-1');
        expect(init?.method).toBe('delete');
        expect(JSON.parse(String(init?.body))).toEqual({ reason: 'Spam' });
        expect(wrapper.emitted('changed')).toHaveLength(1);
        expect(wrapper.find('form').exists()).toBe(false);
    });

    it('mutes the author with a reason and minutes', async () => {
        fetchMock.mockResolvedValue(answer(204));
        const wrapper = render();

        await open(wrapper, 'Mute author');
        const [reason, minutes] = wrapper.findAll('input');
        await reason!.setValue('Flaming');
        await minutes!.setValue('30');
        await wrapper.get('form').trigger('submit');
        await flushPromises();

        const [url, init] = fetchMock.mock.calls[0]!;
        expect(url).toBe('/admin/rooms/match/m-1/mutes/u-2');
        expect(init?.method).toBe('post');
        expect(JSON.parse(String(init?.body))).toEqual({
            reason: 'Flaming',
            minutes: 30,
        });
        expect(wrapper.emitted('changed')).toHaveLength(1);
    });

    it('offers no mute for a line without an author', () => {
        const wrapper = render(null);

        expect(
            wrapper.findAll('button').map((button) => button.text()),
        ).toEqual(['Remove line']);
    });

    it('shows the refusal and keeps the form', async () => {
        fetchMock.mockResolvedValue(
            answer(422, {
                errors: { reason: ['The reason field is required.'] },
            }),
        );
        const wrapper = render();

        await open(wrapper, 'Remove line');
        await wrapper.get('form').trigger('submit');
        await flushPromises();

        expect(wrapper.get('[role="alert"]').text()).toBe(
            'The reason field is required.',
        );
        expect(wrapper.emitted('changed')).toBeUndefined();
        expect(wrapper.find('form').exists()).toBe(true);
    });

    it('says so when the server cannot be reached, and keeps the form', async () => {
        fetchMock.mockRejectedValue(new TypeError('Failed to fetch'));
        const wrapper = render();

        await open(wrapper, 'Remove line');
        await wrapper.get('input').setValue('Spam');
        await wrapper.get('form').trigger('submit');
        await flushPromises();

        expect(wrapper.get('[role="alert"]').text()).toBe(
            'The server could not be reached. Try again.',
        );
        expect(wrapper.emitted('changed')).toBeUndefined();
        expect(wrapper.find('form').exists()).toBe(true);
    });

    it('says something when the refusal carries no sentence', async () => {
        fetchMock.mockResolvedValue(answer(500));
        const wrapper = render();

        await open(wrapper, 'Remove line');
        await wrapper.get('form').trigger('submit');
        await flushPromises();

        expect(wrapper.get('[role="alert"]').text()).toBe(
            'That did not work. Try again.',
        );
    });

    it('names the author on each button, for a screen reader', () => {
        const wrapper = render();

        expect(
            wrapper
                .findAll('button')
                .map((button) => button.attributes('aria-label')),
        ).toEqual(['Remove line by Bob', 'Mute Bob']);
    });
});
