import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { createRenderer, defineComponent } from 'vue';

/**
 * The client fallback for #340: a dropped socket must not freeze the wall
 * silently. `pushState` flips to `'down'` — and polling starts — on a
 * channel error, when `subscribed` never fires within the grace window, or
 * when the page carries no Reverb key at all; it flips back to `'up'` and
 * polling stops once `subscribed` fires.
 *
 * Vitest runs in the `node` environment (`vitest.config.ts`), so `window`
 * and `document` are stubbed rather than pulling jsdom in — the same
 * approach `useNotificationInbox.test.ts` takes, whose channel this
 * composable's own docblock points at. `@laravel/echo-vue` is mocked with a
 * channel double that records the `subscribed`/`error` callbacks so a test
 * can fire them by hand, the way a real reconnect or a real subscription
 * failure would. `@inertiajs/vue3`'s `usePage()` is mocked to a page this
 * file controls, since the composable reads `page.props.reverb.key` from it
 * directly rather than taking it as a parameter.
 *
 * `onMounted`/`onBeforeUnmount` only fire inside an active component
 * instance; there is no `@vue/test-utils` in this project (`package.json`),
 * so `mountWall()` below drives a `defineComponent` through a minimal custom
 * renderer instead of a DOM one — it never touches an element, it only
 * needs Vue's lifecycle to run.
 */
const pageState = vi.hoisted(() => ({
    props: {
        reverb: { key: 'app-key' } as { key?: string | null } | null,
        auth: { user: { id: 'u-1' } } as { user: { id: string } | null } | null,
    },
}));

vi.mock('@inertiajs/vue3', () => ({
    usePage: () => pageState,
}));

// The real `trans()` boots laravel-vue-i18n against `document`, which this
// node-environment file only stubs: the key with its replacements is enough.
vi.mock('laravel-vue-i18n', () => ({
    trans: (key: string, replace: Record<string, string> = {}) =>
        Object.entries(replace).reduce(
            (text, [name, value]) => text.replace(`:${name}`, value),
            key,
        ),
}));

type ChannelHandlers = {
    subscribed: (() => void) | null;
    error: ((event: unknown) => void) | null;
};

const echoMock = vi.hoisted(() => {
    const handlers: ChannelHandlers = { subscribed: null, error: null };

    const channel = {
        subscribed: vi.fn((cb: () => void) => {
            handlers.subscribed = cb;

            return channel;
        }),
        error: vi.fn((cb: (event: unknown) => void) => {
            handlers.error = cb;

            return channel;
        }),
        listen: vi.fn(() => channel),
        stopListening: vi.fn(() => channel),
    };

    return {
        handlers,
        channel,
        privateFn: vi.fn<(name: string) => typeof channel>(() => channel),
        leave: vi.fn(),
        throwOnPrivate: false,
    };
});

vi.mock('@laravel/echo-vue', () => ({
    echo: vi.fn(() => ({
        private: (name: string) => {
            if (echoMock.throwOnPrivate) {
                throw new Error('Echo has not been configured');
            }

            return echoMock.privateFn(name);
        },
        leave: echoMock.leave,
    })),
}));

/** A no-op renderer: nothing here is ever painted, only mounted and torn down. */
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
        syncedAt: '2026-09-24T10:00:00+00:00',
    };
}

const endpoints = {
    messages: '/live/shoutbox/messages',
    post: '/live/shoutbox',
};

function okFeed(): Response {
    return {
        ok: true,
        status: 200,
        json: () =>
            Promise.resolve({
                lines: [],
                hasMore: false,
                removed: [],
                syncedAt: '2026-09-24T10:05:00+00:00',
            }),
    } as unknown as Response;
}

function feedWith(lines: unknown[]): Response {
    return {
        ok: true,
        status: 200,
        json: () =>
            Promise.resolve({
                lines,
                hasMore: false,
                removed: [],
                syncedAt: '2026-09-24T10:05:00+00:00',
            }),
    } as unknown as Response;
}

function listenerFor(event: string): ((payload: unknown) => void) | undefined {
    const calls = echoMock.channel.listen.mock.calls as unknown as Array<
        [string, (payload: unknown) => void]
    >;

    return calls.find(([name]) => name === event)?.[1];
}

/** The read-marker writes `fetchMock` saw, as the message ids they carried. */
function readWrites(): string[] {
    return fetchMock.mock.calls
        .filter(([url]) => url === '/live/rooms/match/m-1/read')
        .map(([, init]) => {
            const body = JSON.parse(String(init?.body ?? '{}')) as {
                message?: string;
            };

            return body.message ?? '';
        });
}

/** A fresh module per test: `holders` is module-scoped on purpose. */
async function loadComposable() {
    vi.resetModules();

    return (await import('./useRoomWall')).useRoomWall;
}

function mountWall(
    useRoomWall: Awaited<ReturnType<typeof loadComposable>>,
    wallEndpoints: Parameters<typeof useRoomWall>[1] = endpoints,
) {
    let api!: ReturnType<typeof useRoomWall>;

    const app = createApp(
        defineComponent({
            setup() {
                api = useRoomWall(wall(), wallEndpoints);

                return () => null;
            },
        }),
    );

    app.mount(nodeOps.createElement());

    return { api: api!, unmount: () => app.unmount() };
}

const fetchMock = vi.fn<typeof fetch>();

describe('useRoomWall — the client fallback (#340)', () => {
    beforeEach(() => {
        vi.useFakeTimers();
        vi.stubGlobal('window', { location: { origin: 'http://sxlan.test' } });
        vi.stubGlobal('document', {
            cookie: 'XSRF-TOKEN=token',
            documentElement: { lang: 'en' },
            visibilityState: 'visible',
        });
        vi.stubGlobal('fetch', fetchMock);
        fetchMock.mockReset();
        fetchMock.mockResolvedValue(okFeed());

        pageState.props.reverb = { key: 'app-key' };
        echoMock.handlers.subscribed = null;
        echoMock.handlers.error = null;
        echoMock.throwOnPrivate = false;
        echoMock.privateFn.mockClear();
        echoMock.leave.mockClear();
        echoMock.channel.listen.mockClear();
        pageState.props.auth = { user: { id: 'u-1' } };
    });

    afterEach(() => {
        vi.unstubAllGlobals();
        vi.useRealTimers();
    });

    it('polls when the channel never subscribes', async () => {
        const useRoomWall = await loadComposable();
        const { api } = mountWall(useRoomWall);

        expect(api.pushState.value).toBe('up');
        expect(fetchMock).not.toHaveBeenCalled();

        // The 10 s grace window passes with `subscribed` never firing.
        await vi.advanceTimersByTimeAsync(10_000);

        expect(api.pushState.value).toBe('down');
        expect(fetchMock).not.toHaveBeenCalled();

        // The first 15 s poll tick.
        await vi.advanceTimersByTimeAsync(15_000);

        expect(fetchMock).toHaveBeenCalledTimes(1);

        // And it keeps polling.
        await vi.advanceTimersByTimeAsync(15_000);

        expect(fetchMock).toHaveBeenCalledTimes(2);
    });

    it('stops polling once subscribed fires', async () => {
        const useRoomWall = await loadComposable();
        const { api } = mountWall(useRoomWall);

        await vi.advanceTimersByTimeAsync(10_000);
        expect(api.pushState.value).toBe('down');

        await vi.advanceTimersByTimeAsync(15_000);
        expect(fetchMock).toHaveBeenCalledTimes(1);

        // The channel confirms — a reconnect, or a late first subscription.
        echoMock.handlers.subscribed?.();
        await vi.waitFor(() => expect(api.pushState.value).toBe('up'));

        // `onSubscribed` itself asks for a catch-up once.
        expect(fetchMock).toHaveBeenCalledTimes(2);

        const afterSubscribed = fetchMock.mock.calls.length;

        await vi.advanceTimersByTimeAsync(60_000);

        expect(fetchMock).toHaveBeenCalledTimes(afterSubscribed);
    });

    it('polls when the page carries no reverb key', async () => {
        pageState.props.reverb = { key: '' };

        const useRoomWall = await loadComposable();
        const { api } = mountWall(useRoomWall);

        expect(api.pushState.value).toBe('down');
        expect(echoMock.privateFn).not.toHaveBeenCalled();

        await vi.advanceTimersByTimeAsync(15_000);

        expect(fetchMock).toHaveBeenCalledTimes(1);
    });

    it('subscribes exactly once when the page carries a reverb key', async () => {
        const useRoomWall = await loadComposable();
        mountWall(useRoomWall);

        // The room channel once, plus the viewer's own user channel for
        // `room.mute.changed` (#352) — the bell's, which is never left here.
        const names = echoMock.privateFn.mock.calls.map(([name]) => name);

        expect(names.filter((name) => name.startsWith('community.'))).toEqual([
            'community.room.room-1',
        ]);
        expect(names).toContain('Konventix.Identity.Models.User.u-1');
    });

    it('goes down and polls on a channel error, without freezing silently', async () => {
        const useRoomWall = await loadComposable();
        const { api } = mountWall(useRoomWall);

        expect(api.pushState.value).toBe('up');

        echoMock.handlers.error?.(new Error('pusher:subscription_error'));

        expect(api.pushState.value).toBe('down');

        await vi.advanceTimersByTimeAsync(15_000);

        expect(fetchMock).toHaveBeenCalledTimes(1);
    });

    it('stops polling on unmount', async () => {
        const useRoomWall = await loadComposable();
        const { api, unmount } = mountWall(useRoomWall);

        await vi.advanceTimersByTimeAsync(10_000);
        expect(api.pushState.value).toBe('down');

        unmount();

        await vi.advanceTimersByTimeAsync(60_000);

        expect(fetchMock).not.toHaveBeenCalled();
    });
    // #324: a screen reader hears lines as they arrive, never the page the
    // wall opened with nor what a catch-up brings back.
    it('announces a line that arrives live and nothing a catch-up brings', async () => {
        fetchMock.mockResolvedValue(
            feedWith([
                {
                    id: '01J00000000000000000000001',
                    roomId: 'room-1',
                    authorUserId: 'u-2',
                    authorDisplayName: 'Bob',
                    body: 'aus dem Catch-up',
                    postedAt: '2026-09-24T10:01:00+00:00',
                },
            ]),
        );

        const useRoomWall = await loadComposable();
        const { api } = mountWall(useRoomWall);

        echoMock.handlers.subscribed?.();
        await vi.waitFor(() => expect(api.entries.value).toHaveLength(1));

        expect(api.liveAnnouncement.value).toBe('');

        listenerFor('.shoutbox.message.posted')?.({
            id: '01J00000000000000000000002',
            roomId: 'room-1',
            authorUserId: 'u-3',
            authorDisplayName: 'Cleo',
            body: 'Live!',
            postedAt: '2026-09-24T10:02:00+00:00',
        });

        expect(api.liveAnnouncement.value).toBe('Cleo: Live!');

        // The same line again (a reconnect re-delivers it): no second announcement.
        api.liveAnnouncement.value = '';
        listenerFor('.shoutbox.message.posted')?.({
            id: '01J00000000000000000000002',
            roomId: 'room-1',
            authorUserId: 'u-3',
            authorDisplayName: 'Cleo',
            body: 'Live!',
            postedAt: '2026-09-24T10:02:00+00:00',
        });

        expect(api.liveAnnouncement.value).toBe('');
    });

    // S15-17: the viewer's own line is on their screen already — even when
    // its broadcast overtakes the answer to their own post.
    it("does not announce the viewer's own line", async () => {
        const useRoomWall = await loadComposable();
        const { api } = mountWall(useRoomWall);

        listenerFor('.shoutbox.message.posted')?.({
            id: '01J00000000000000000000003',
            roomId: 'room-1',
            authorUserId: 'u-1',
            authorDisplayName: 'Me',
            body: 'Mein Satz',
            postedAt: '2026-09-24T10:03:00+00:00',
        });

        expect(api.entries.value).toHaveLength(1);
        expect(api.liveAnnouncement.value).toBe('');
    });

    it('announces a game line by its in-game name', async () => {
        const useRoomWall = await loadComposable();
        const { api } = mountWall(useRoomWall);

        listenerFor('.shoutbox.message.posted')?.({
            id: '01J00000000000000000000004',
            roomId: 'room-1',
            authorUserId: null,
            authorDisplayName: null,
            body: 'gg',
            postedAt: '2026-09-24T10:04:00+00:00',
            source: 'game',
            authorLabel: 'xX_Sniper_Xx',
        });

        expect(api.liveAnnouncement.value).toBe(
            'xX_Sniper_Xx said in the game: gg',
        );
    });

    // A live region speaks only when its text changes: two lines that read
    // the same ("gg" twice) must both be heard.
    it('announces the same sentence again for the next line that reads the same', async () => {
        const useRoomWall = await loadComposable();
        const { api } = mountWall(useRoomWall);
        const gg = (id: string) => ({
            id,
            roomId: 'room-1',
            authorUserId: 'u-3',
            authorDisplayName: 'Cleo',
            body: 'gg',
            postedAt: '2026-09-24T10:05:00+00:00',
        });

        listenerFor('.shoutbox.message.posted')?.(
            gg('01J00000000000000000000005'),
        );
        const first = api.liveAnnouncement.value;

        listenerFor('.shoutbox.message.posted')?.(
            gg('01J00000000000000000000006'),
        );
        const second = api.liveAnnouncement.value;

        listenerFor('.shoutbox.message.posted')?.(
            gg('01J00000000000000000000007'),
        );

        expect(first).toBe('Cleo: gg');
        expect(second).not.toBe(first);
        expect(second.trim()).toBe('Cleo: gg');
        expect(api.liveAnnouncement.value).not.toBe(second);
        expect(api.liveAnnouncement.value.trim()).toBe('Cleo: gg');
    });

    // Spec A7.1: the newest line is marked read while the wall is visible,
    // at most one write per 10 s, never for a hidden tab, and not at all
    // where nothing tracks reading.
    it('marks the newest line read only while the page is visible, debounced', async () => {
        const useRoomWall = await loadComposable();
        const { api } = mountWall(useRoomWall, {
            ...endpoints,
            read: '/live/rooms/match/m-1/read',
        });

        api.markSeen();
        expect(readWrites()).toEqual([]);

        const post = listenerFor('.shoutbox.message.posted');
        post?.({
            id: '01J00000000000000000000005',
            roomId: 'room-1',
            authorUserId: 'u-2',
            authorDisplayName: 'Bob',
            body: 'eins',
            postedAt: '2026-09-24T10:05:00+00:00',
        });
        api.markSeen();
        expect(readWrites()).toEqual(['01J00000000000000000000005']);

        post?.({
            id: '01J00000000000000000000006',
            roomId: 'room-1',
            authorUserId: 'u-2',
            authorDisplayName: 'Bob',
            body: 'zwei',
            postedAt: '2026-09-24T10:06:00+00:00',
        });
        api.markSeen();
        expect(readWrites()).toHaveLength(1);

        await vi.advanceTimersByTimeAsync(10_000);
        expect(readWrites()).toEqual([
            '01J00000000000000000000005',
            '01J00000000000000000000006',
        ]);

        (document as { visibilityState: string }).visibilityState = 'hidden';
        post?.({
            id: '01J00000000000000000000007',
            roomId: 'room-1',
            authorUserId: 'u-2',
            authorDisplayName: 'Bob',
            body: 'drei',
            postedAt: '2026-09-24T10:07:00+00:00',
        });
        api.markSeen();
        await vi.advanceTimersByTimeAsync(20_000);
        expect(readWrites()).toHaveLength(2);
    });

    it('marks a removed line never, and the line before it instead', async () => {
        const useRoomWall = await loadComposable();
        const { api } = mountWall(useRoomWall, {
            ...endpoints,
            read: '/live/rooms/match/m-1/read',
        });

        listenerFor('.shoutbox.message.posted')?.({
            id: '01J00000000000000000000008',
            roomId: 'room-1',
            authorUserId: 'u-2',
            authorDisplayName: 'Bob',
            body: 'bleibt',
            postedAt: '2026-09-24T10:08:00+00:00',
        });
        listenerFor('.shoutbox.message.posted')?.({
            id: '01J00000000000000000000009',
            roomId: 'room-1',
            authorUserId: 'u-2',
            authorDisplayName: 'Bob',
            body: 'geht',
            postedAt: '2026-09-24T10:09:00+00:00',
        });
        listenerFor('.shoutbox.message.removed')?.({
            id: '01J00000000000000000000009',
            roomId: 'room-1',
            removedAt: '2026-09-24T10:10:00+00:00',
        });

        api.markSeen();

        expect(readWrites()).toEqual(['01J00000000000000000000008']);
    });

    it('writes no read marker where the wall has no read endpoint', async () => {
        const useRoomWall = await loadComposable();
        const { api } = mountWall(useRoomWall);

        listenerFor('.shoutbox.message.posted')?.({
            id: '01J0000000000000000000000A',
            roomId: 'room-1',
            authorUserId: 'u-2',
            authorDisplayName: 'Bob',
            body: 'hallo',
            postedAt: '2026-09-24T10:11:00+00:00',
        });
        api.markSeen();

        expect(fetchMock).not.toHaveBeenCalled();
    });
});
