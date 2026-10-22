// @vitest-environment jsdom
import { flushPromises, mount } from '@vue/test-utils';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { RoomDeskActions } from './deskActions';
import RoomWall from './RoomWall.vue';
import type { WallEntry } from './wall';

/**
 * Spec A7.2: the wall in the console's desk mode. No room channel is joined
 * (the admin host cannot join a brand app's channels) though the page
 * carries a Reverb key; the wall polls from the start and catches up when
 * the inbox bumps `refreshKey`; every line a person wrote carries the
 * desk's moderation instead of the report button, and the system's own and
 * a removed line carry none.
 */
function interpolate(
    key: string,
    replace: Record<string, string> = {},
): string {
    return Object.entries(replace).reduce(
        (text, [name, value]) => text.replace(`:${name}`, value),
        key,
    );
}

vi.mock('laravel-vue-i18n', () => ({
    trans: (key: string, replace: Record<string, string> = {}) =>
        Object.entries(replace).reduce(
            (text, [name, value]) => text.replace(`:${name}`, value),
            key,
        ),
}));

vi.mock('@/lib/datetime', () => ({
    formatTime: () => '10:00',
    formatDateTime: (value: string) => value,
}));

vi.mock('vue-sonner', () => ({ toast: { error: vi.fn() } }));

vi.mock('@inertiajs/vue3', () => ({
    usePage: () => ({
        props: { reverb: { key: 'key' }, auth: { user: { id: 'u-1' } } },
    }),
}));

const echoMock = vi.hoisted(() => {
    const channel = {
        subscribed: vi.fn(() => channel),
        error: vi.fn(() => channel),
        listen: vi.fn(() => channel),
        stopListening: vi.fn(() => channel),
    };

    return { channel, privateFn: vi.fn(() => channel), leave: vi.fn() };
});

vi.mock('@laravel/echo-vue', () => ({
    echo: vi.fn(() => ({
        private: echoMock.privateFn,
        leave: echoMock.leave,
    })),
}));

const fetchMock = vi.fn<typeof fetch>();

const actions: RoomDeskActions = {
    remove: (id) => `/admin/rooms/match/m-1/lines/${id}`,
    mute: (id) => `/admin/rooms/match/m-1/mutes/${id}`,
    lock: '/admin/rooms/match/m-1/lock',
    unlock: '/admin/rooms/match/m-1/lock',
};

function line(id: string, fields: Record<string, unknown> = {}): WallEntry {
    return {
        id,
        roomId: 'room-1',
        authorUserId: 'u-2',
        authorUsername: 'bob',
        authorDisplayName: 'Bob',
        body: 'Hallo',
        postedAt: '2026-10-06T10:00:00+00:00',
        ...fields,
    } as unknown as WallEntry;
}

function render(lines: WallEntry[], desk: boolean, refreshKey = 0) {
    return mount(RoomWall, {
        props: {
            wall: {
                roomId: 'room-1',
                lines,
                hasOlder: false,
                notice: null,
                mute: null,
                retryAfterSeconds: null,
                maxLength: 500,
                syncedAt: '2026-10-06T10:00:00+00:00',
            },
            endpoints: {
                messages: '/admin/rooms/match/m-1/lines',
                post: '/admin/rooms/match/m-1/lines',
            },
            viewerId: 'u-1',
            reportable: true,
            desk,
            deskActions: desk ? actions : null,
            refreshKey,
        },
        global: { mocks: { $t: interpolate } },
    });
}

const lines = [
    line('01J00000000000000000000001'),
    line('01J00000000000000000000002', {
        authorUserId: null,
        authorUsername: null,
        authorDisplayName: null,
        body: null,
        source: 'system',
        systemKind: 'started',
        params: {},
    }),
    line('01J00000000000000000000003', {
        authorUserId: null,
        authorUsername: null,
        authorDisplayName: null,
        source: 'game',
        authorLabel: 'player',
    }),
    {
        id: '01J00000000000000000000004',
        roomId: 'room-1',
        removedAt: '2026-10-06T10:00:00+00:00',
    } as unknown as WallEntry,
];

describe('RoomWall in desk mode', () => {
    beforeEach(() => {
        vi.useFakeTimers();
        vi.stubGlobal('fetch', fetchMock);
        fetchMock.mockReset();
        fetchMock.mockResolvedValue({
            ok: true,
            status: 200,
            json: () =>
                Promise.resolve({
                    lines: [],
                    removed: [],
                    hasMore: false,
                    syncedAt: '2026-10-06T10:01:00+00:00',
                }),
        } as unknown as Response);
        echoMock.privateFn.mockClear();
        Object.defineProperty(document, 'visibilityState', {
            configurable: true,
            value: 'visible',
        });
    });

    afterEach(() => {
        vi.useRealTimers();
        vi.unstubAllGlobals();
    });

    it('moderates the lines people wrote — web and game — and no other', () => {
        const wrapper = render(lines, true);

        expect(wrapper.findAll('button').map((b) => b.text())).toEqual(
            expect.arrayContaining(['Remove line', 'Mute author']),
        );
        // Bob's web line has both; the game line of an unlinked player only "Remove line".
        expect(
            wrapper.findAll('button').filter((b) => b.text() === 'Remove line'),
        ).toHaveLength(2);
        expect(
            wrapper.findAll('button').filter((b) => b.text() === 'Mute author'),
        ).toHaveLength(1);
        expect(
            wrapper.findAll('button[aria-label="Report message"]'),
        ).toHaveLength(0);

        wrapper.unmount();
    });

    it('keeps the report button and no moderation outside desk mode', () => {
        const wrapper = render(lines, false);

        expect(
            wrapper.findAll('button[aria-label="Report message"]'),
        ).toHaveLength(1);
        expect(wrapper.text()).not.toContain('Remove line');

        wrapper.unmount();
    });

    it('joins no room channel, though the page carries a Reverb key', () => {
        const wrapper = render(lines, true);

        expect(echoMock.privateFn).not.toHaveBeenCalled();
        expect(wrapper.text()).not.toContain('Live updates are paused');

        wrapper.unmount();
    });

    it('joins the room channel outside desk mode', () => {
        const wrapper = render(lines, false);

        expect(echoMock.privateFn).toHaveBeenCalledWith(
            'community.room.room-1',
        );

        wrapper.unmount();
    });

    it('polls every 15 seconds from the start', async () => {
        const wrapper = render(lines, true);

        expect(fetchMock).not.toHaveBeenCalled();

        await vi.advanceTimersByTimeAsync(15_000);

        const urls = fetchMock.mock.calls.map(([url]) => String(url));
        expect(urls).toHaveLength(1);
        expect(urls[0]).toContain('/admin/rooms/match/m-1/lines');
        expect(urls[0]).toContain('after=');

        wrapper.unmount();
    });

    it('catches up when the inbox bumps the refresh key', async () => {
        const wrapper = render(lines, true, 0);

        await wrapper.setProps({ refreshKey: 1 });
        await flushPromises();

        expect(fetchMock).toHaveBeenCalledTimes(1);
        expect(String(fetchMock.mock.calls[0]![0])).toContain('after=');

        wrapper.unmount();
    });

    it('moves focus to the wall after a moderation action, since the focused control goes with the line', async () => {
        const wrapper = mount(RoomWall, {
            props: {
                wall: {
                    roomId: 'room-1',
                    lines: [line('01J00000000000000000000001')],
                    hasOlder: false,
                    notice: null,
                    mute: null,
                    retryAfterSeconds: null,
                    maxLength: 500,
                    syncedAt: '2026-10-06T10:00:00+00:00',
                },
                endpoints: {
                    messages: '/admin/rooms/match/m-1/lines',
                    post: '/admin/rooms/match/m-1/lines',
                },
                viewerId: 'u-1',
                desk: true,
                deskActions: actions,
            },
            global: { mocks: { $t: interpolate } },
            attachTo: document.body,
        });

        await wrapper
            .get('button[aria-label="Remove line by Bob"]')
            .trigger('click');
        await wrapper.get('input').setValue('Spam');
        await wrapper.get('form').trigger('submit');
        await flushPromises();

        expect(document.activeElement).toBe(
            wrapper.get('[aria-label="Message history"]').element,
        );

        wrapper.unmount();
    });
});
