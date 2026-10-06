import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { createRenderer, defineComponent } from 'vue';

/**
 * #352 / #324: the wall learns about a lock, a close, a reopen and a mute
 * from the socket, and a push it missed from the next heartbeat's state.
 *
 * Same harness as `useRoomWall.test.ts`: a custom no-DOM renderer only to
 * run the lifecycle, `@laravel/echo-vue` mocked with a channel that records
 * its listeners by event name so a test can fire a broadcast by hand, and
 * `usePage()` mocked to a page this file controls.
 */
const pageState = vi.hoisted(() => ({
    props: {
        reverb: { key: 'app-key' } as { key?: string | null },
        auth: { user: { id: 'viewer-1' } },
    },
}));

vi.mock('@inertiajs/vue3', () => ({ usePage: () => pageState }));
vi.mock('vue-sonner', () => ({ toast: { error: vi.fn() } }));

// The real `trans()` boots laravel-vue-i18n against `document`, which these
// node-environment files only stub: the key with its replacements is enough,
// and `transChoice` picks the "{1}" or the "[2,*]" half by hand.
vi.mock('laravel-vue-i18n', () => {
    const fill = (text: string, replace: Record<string, unknown> = {}) =>
        Object.entries(replace).reduce(
            (result, [name, value]) =>
                result.replace(`:${name}`, String(value)),
            text,
        );

    return {
        trans: fill,
        transChoice: (key: string, count: number) =>
            fill(
                (key.split('|')[count === 1 ? 0 : 1] ?? key).replace(
                    /^(\{\d+\}|\[[^\]]*\])\s*/,
                    '',
                ),
                { count },
            ),
    };
});

const echoMock = vi.hoisted(() => {
    const listeners = new Map<string, (payload: unknown) => void>();
    const names: string[] = [];

    const channel = {
        subscribed: vi.fn(() => channel),
        error: vi.fn(() => channel),
        listen: vi.fn((event: string, callback: (payload: unknown) => void) => {
            listeners.set(event, callback);

            return channel;
        }),
        stopListening: vi.fn((event: string) => {
            listeners.delete(event);

            return channel;
        }),
    };

    return {
        listeners,
        names,
        channel,
        leave: vi.fn(),
    };
});

vi.mock('@laravel/echo-vue', () => ({
    echo: vi.fn(() => ({
        private: (name: string) => {
            echoMock.names.push(name);

            return echoMock.channel;
        },
        leave: echoMock.leave,
    })),
}));

const nodeOps = {
    createElement: () => ({}),
    createText: () => ({}),
    createComment: () => ({}),
    setText: () => {},
    setElementText: () => {},
    insert: () => {},
    remove: () => {},
    parentNode: () => null,
    nextSibling: () => null,
    querySelector: () => null,
    setScopeId: () => {},
    cloneNode: () => ({}),
    patchProp: () => {},
} as const;

const { createApp } = createRenderer(nodeOps as never);

function wall(): Konventix.Community.Data.ShoutboxWallData {
    return {
        roomId: 'room-1',
        lines: [],
        hasOlder: false,
        notice: null,
        mute: null,
        retryAfterSeconds: null,
        maxLength: 500,
        syncedAt: '2026-10-18T20:00:00+00:00',
    };
}

async function mountWall(
    options: { readOnly?: boolean; notice?: string } = {},
) {
    vi.resetModules();
    const { useRoomWall } = await import('./useRoomWall');

    let api!: ReturnType<typeof useRoomWall>;

    const app = createApp(
        defineComponent({
            setup() {
                api = useRoomWall(
                    { ...wall(), notice: options.notice ?? null },
                    {
                        messages: '/rooms/messages',
                        post: '/rooms/post',
                    },
                    { readOnly: options.readOnly },
                );

                return () => null;
            },
        }),
    );

    app.mount({} as never);

    return { api, unmount: () => app.unmount() };
}

function fire(event: string, payload: unknown): void {
    const handler = echoMock.listeners.get(event);

    if (handler === undefined) {
        throw new Error(`Nothing listens for ${event}`);
    }

    handler(payload);
}

const state = (
    name: string,
    notice: 'room_locked' | 'room_closed' | null,
    roomId = 'room-1',
) => ({ roomId, state: name, notice, at: '2026-10-18T20:00:00+00:00' });

beforeEach(() => {
    vi.useFakeTimers();
    vi.stubGlobal('document', { visibilityState: 'visible', cookie: '' });
    vi.stubGlobal('window', { location: { origin: 'http://localhost' } });
    echoMock.listeners.clear();
    echoMock.names.length = 0;
    echoMock.leave.mockClear();
    echoMock.channel.stopListening.mockClear();
});

afterEach(() => {
    vi.useRealTimers();
    vi.unstubAllGlobals();
});

describe('room state', () => {
    it('closes the compose box on room.locked and opens it on room.unlocked', async () => {
        const { api } = await mountWall();

        expect(api.canWrite.value).toBe(true);

        fire('.room.locked', state('locked', 'room_locked'));

        expect(api.canWrite.value).toBe(false);
        expect(api.notice.value).toContain('locked');

        fire('.room.unlocked', state('unlocked', null));

        expect(api.canWrite.value).toBe(true);
        expect(api.notice.value).toBeNull();
    });

    it('ignores a change for another room', async () => {
        const { api } = await mountWall();

        fire('.room.locked', state('locked', 'room_locked', 'room-2'));

        expect(api.canWrite.value).toBe(true);
    });

    it('stays shut when a closed room reopens but is still locked', async () => {
        const { api } = await mountWall();

        fire('.room.closed', state('closed', 'room_closed'));
        fire('.room.reopened', state('reopened', 'room_locked'));

        expect(api.canWrite.value).toBe(false);
        expect(api.notice.value).toContain('locked');

        fire('.room.unlocked', state('unlocked', null));

        expect(api.canWrite.value).toBe(true);
    });

    it('announces a state change once, in the live region', async () => {
        const { api } = await mountWall();

        fire('.room.locked', state('locked', 'room_locked'));

        expect(api.announcements.value).toHaveLength(1);
        expect(api.announcements.value[0]?.text).toContain('locked');
    });
});

describe('mute', () => {
    it("listens on the viewer's own user channel and holds the compose box while muted", async () => {
        const { api } = await mountWall();

        expect(echoMock.names).toContain(
            'Konventix.Identity.Models.User.viewer-1',
        );

        fire('.room.mute.changed', {
            roomId: 'room-1',
            muted: true,
            reason: 'Spam',
            expiresAt: null,
        });

        expect(api.canWrite.value).toBe(false);
        expect(api.refusal.value).toContain('Spam');

        fire('.room.mute.changed', {
            roomId: 'room-1',
            muted: false,
            reason: null,
            expiresAt: null,
        });

        expect(api.canWrite.value).toBe(true);
        expect(api.refusal.value).toBeNull();
    });

    it('counts a timed mute down and releases it by itself', async () => {
        const { api } = await mountWall();

        fire('.room.mute.changed', {
            roomId: 'room-1',
            muted: true,
            reason: 'Cool down',
            expiresAt: new Date(Date.now() + 30_000).toISOString(),
        });

        expect(api.remaining.value).toBe(30);

        vi.advanceTimersByTime(30_000);

        expect(api.canWrite.value).toBe(true);
    });

    it('ignores a mute in another room', async () => {
        const { api } = await mountWall();

        fire('.room.mute.changed', {
            roomId: 'room-2',
            muted: true,
            reason: 'Elsewhere',
            expiresAt: null,
        });

        expect(api.canWrite.value).toBe(true);
    });

    it("stops listening on unmount without leaving the bell's user channel", async () => {
        const { unmount } = await mountWall();

        unmount();

        expect(echoMock.channel.stopListening).toHaveBeenCalledWith(
            '.room.mute.changed',
            expect.any(Function),
        );
        expect(echoMock.leave).toHaveBeenCalledWith('community.room.room-1');
        expect(echoMock.leave).not.toHaveBeenCalledWith(
            'Konventix.Identity.Models.User.viewer-1',
        );
    });
});

describe('server state from the heartbeat', () => {
    it('releases a hold a missed push left behind', async () => {
        const { api } = await mountWall();

        fire('.room.mute.changed', {
            roomId: 'room-1',
            muted: true,
            reason: 'Spam',
            expiresAt: null,
        });
        expect(api.canWrite.value).toBe(false);

        // The unmute broadcast never arrived; the next beat says so.
        api.applyServerState({
            notice: null,
            mute: null,
            retryAfterSeconds: null,
        });

        expect(api.canWrite.value).toBe(true);
    });

    it('takes a lock the socket missed, and does not restart a running mute countdown', async () => {
        const { api } = await mountWall();

        api.applyServerState({
            notice: 'The wall is locked right now. You cannot post at the moment.',
            mute: 'You cannot post for 30 seconds: Spam',
            retryAfterSeconds: 30,
        });

        expect(api.canWrite.value).toBe(false);

        vi.advanceTimersByTime(5_000);
        expect(api.remaining.value).toBe(25);

        api.applyServerState({
            notice: 'The wall is locked right now. You cannot post at the moment.',
            mute: 'You cannot post for 25 seconds: Spam',
            retryAfterSeconds: 25,
        });

        expect(api.remaining.value).toBe(25);
    });
});

describe('announcements', () => {
    const line = (id: string, author: string) => ({
        id,
        roomId: 'room-1',
        authorUserId: author,
        authorDisplayName: 'Ada',
        body: 'Hallo',
        postedAt: '2026-10-18T20:00:00+00:00',
    });

    it("announces a line from somebody else once, never the viewer's own, never a repeat", async () => {
        const { api } = await mountWall();

        fire('.shoutbox.message.posted', line('01A', 'u2'));
        fire('.shoutbox.message.posted', line('01A', 'u2'));
        fire('.shoutbox.message.posted', line('01B', 'viewer-1'));

        expect(api.announcements.value.map((entry) => entry.text)).toEqual([
            'Ada: Hallo',
        ]);
    });

    it('keeps only the last few, so a burst does not become a transcript', async () => {
        const { api } = await mountWall();

        for (let index = 0; index < 8; index++) {
            fire('.shoutbox.message.posted', line(`01${index}`, 'u2'));
        }

        expect(api.announcements.value.length).toBeLessThanOrEqual(3);
    });
});

describe('holds keep to their own cause', () => {
    it('does not release a mute when the room unlocks', async () => {
        const { api } = await mountWall();

        fire('.room.mute.changed', {
            roomId: 'room-1',
            muted: true,
            reason: 'Spam',
            expiresAt: null,
        });
        fire('.room.unlocked', state('unlocked', null));

        expect(api.canWrite.value).toBe(false);
        expect(api.refusal.value).toContain('Spam');
    });

    it('does not release a lock when a mute is lifted', async () => {
        const { api } = await mountWall();

        fire('.room.locked', state('locked', 'room_locked'));
        fire('.room.mute.changed', {
            roomId: 'room-1',
            muted: true,
            reason: 'Spam',
            expiresAt: null,
        });
        fire('.room.mute.changed', {
            roomId: 'room-1',
            muted: false,
            reason: null,
            expiresAt: null,
        });

        expect(api.canWrite.value).toBe(false);
        expect(api.notice.value).toContain('locked');
    });
});

describe('a read-only room', () => {
    it('stays read-only through an unlock push and a heartbeat that still says read-only', async () => {
        const { api } = await mountWall({
            readOnly: true,
            notice: 'This chat is read-only.',
        });

        expect(api.canWrite.value).toBe(false);

        fire('.room.unlocked', state('unlocked', null));
        api.applyServerState({
            notice: 'This chat is read-only.',
            mute: null,
            retryAfterSeconds: null,
        });

        expect(api.canWrite.value).toBe(false);
        expect(api.notice.value).toBe('This chat is read-only.');
        expect(api.announcements.value).toHaveLength(0);
    });

    it('ignores a state push but reopens within one beat when the match is re-announced', async () => {
        const { api } = await mountWall({
            readOnly: true,
            notice: 'This chat is read-only.',
        });

        fire('.room.reopened', state('reopened', null));

        expect(api.canWrite.value).toBe(false);

        // `subject_closed_at` cleared: the next beat carries no notice.
        api.applyServerState({
            notice: null,
            mute: null,
            retryAfterSeconds: null,
        });

        expect(api.canWrite.value).toBe(true);
        expect(api.notice.value).toBeNull();
        expect(api.announcements.value).toHaveLength(0);
    });
});

describe('what a lifted hold announces', () => {
    const mute = (muted: boolean) => ({
        roomId: 'room-1',
        muted,
        reason: muted ? 'Spam' : null,
        expiresAt: null,
    });

    it('says "post again" only when the composer actually reopened', async () => {
        const { api } = await mountWall();

        fire('.room.locked', state('locked', 'room_locked'));
        fire('.room.unlocked', state('unlocked', null));

        expect(api.canWrite.value).toBe(true);
        expect(api.announcements.value.at(-1)?.text).toBe(
            'You can post here again.',
        );
    });

    it('does not say "post again" for an unlock while muted', async () => {
        const { api } = await mountWall();

        fire('.room.mute.changed', mute(true));
        fire('.room.locked', state('locked', 'room_locked'));
        fire('.room.unlocked', state('unlocked', null));

        expect(api.canWrite.value).toBe(false);

        const texts = api.announcements.value.map((line) => line.text);

        expect(texts).not.toContain('You can post here again.');
        expect(texts.at(-1)).toContain('Spam');
    });

    it('does not say "post again" for an unmute while locked', async () => {
        const { api } = await mountWall();

        fire('.room.locked', state('locked', 'room_locked'));
        fire('.room.mute.changed', mute(true));
        fire('.room.mute.changed', mute(false));

        expect(api.canWrite.value).toBe(false);

        const texts = api.announcements.value.map((line) => line.text);

        expect(texts).not.toContain('You can post here again.');
        expect(texts.at(-1)).toContain('locked');
    });

    it('says "post again" for an unmute that reopens the composer', async () => {
        const { api } = await mountWall();

        fire('.room.mute.changed', mute(true));
        fire('.room.mute.changed', mute(false));

        expect(api.canWrite.value).toBe(true);
        expect(api.announcements.value.at(-1)?.text).toBe(
            'You can post here again.',
        );
    });
});
