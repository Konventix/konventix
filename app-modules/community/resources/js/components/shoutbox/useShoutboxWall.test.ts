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
    props: { reverb: { key: 'app-key' } as { key?: string | null } | null },
}));

vi.mock('@inertiajs/vue3', () => ({
    usePage: () => pageState,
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

/** A fresh module per test: `holders` is module-scoped on purpose. */
async function loadComposable() {
    vi.resetModules();

    return (await import('./useShoutboxWall')).useShoutboxWall;
}

function mountWall(
    useShoutboxWall: Awaited<ReturnType<typeof loadComposable>>,
) {
    let api!: ReturnType<typeof useShoutboxWall>;

    const app = createApp(
        defineComponent({
            setup() {
                api = useShoutboxWall(wall(), endpoints);

                return () => null;
            },
        }),
    );

    app.mount(nodeOps.createElement());

    return { api: api!, unmount: () => app.unmount() };
}

const fetchMock = vi.fn<typeof fetch>();

describe('useShoutboxWall — the client fallback (#340)', () => {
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
    });

    afterEach(() => {
        vi.unstubAllGlobals();
        vi.useRealTimers();
    });

    it('polls when the channel never subscribes', async () => {
        const useShoutboxWall = await loadComposable();
        const { api } = mountWall(useShoutboxWall);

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
        const useShoutboxWall = await loadComposable();
        const { api } = mountWall(useShoutboxWall);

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

        const useShoutboxWall = await loadComposable();
        const { api } = mountWall(useShoutboxWall);

        expect(api.pushState.value).toBe('down');
        expect(echoMock.privateFn).not.toHaveBeenCalled();

        await vi.advanceTimersByTimeAsync(15_000);

        expect(fetchMock).toHaveBeenCalledTimes(1);
    });

    it('subscribes exactly once when the page carries a reverb key', async () => {
        const useShoutboxWall = await loadComposable();
        mountWall(useShoutboxWall);

        expect(echoMock.privateFn).toHaveBeenCalledTimes(1);
        expect(echoMock.privateFn).toHaveBeenCalledWith(
            'community.room.room-1',
        );
    });

    it('goes down and polls on a channel error, without freezing silently', async () => {
        const useShoutboxWall = await loadComposable();
        const { api } = mountWall(useShoutboxWall);

        expect(api.pushState.value).toBe('up');

        echoMock.handlers.error?.(new Error('pusher:subscription_error'));

        expect(api.pushState.value).toBe('down');

        await vi.advanceTimersByTimeAsync(15_000);

        expect(fetchMock).toHaveBeenCalledTimes(1);
    });

    it('stops polling on unmount', async () => {
        const useShoutboxWall = await loadComposable();
        const { api, unmount } = mountWall(useShoutboxWall);

        await vi.advanceTimersByTimeAsync(10_000);
        expect(api.pushState.value).toBe('down');

        unmount();

        await vi.advanceTimersByTimeAsync(60_000);

        expect(fetchMock).not.toHaveBeenCalled();
    });
});
