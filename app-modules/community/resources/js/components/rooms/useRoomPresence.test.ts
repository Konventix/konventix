import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { createRenderer, defineComponent } from 'vue';

/**
 * #352 / #324: the heartbeat's three answers (a list, "leave", "slow
 * down"), live deltas on the room channel, the hub scope, and the resync
 * after a dropped socket. Same no-DOM harness as the wall's tests.
 */
const echoMock = vi.hoisted(() => {
    const listeners = new Map<string, (payload: unknown) => void>();
    const handlers: { subscribed: (() => void) | null } = { subscribed: null };

    const channel = {
        subscribed: vi.fn((callback: () => void) => {
            handlers.subscribed = callback;

            return channel;
        }),
        listen: vi.fn((event: string, callback: (payload: unknown) => void) => {
            listeners.set(event, callback);

            return channel;
        }),
        stopListening: vi.fn((event: string) => {
            listeners.delete(event);

            return channel;
        }),
    };

    return { listeners, handlers, channel, privateFn: vi.fn(() => channel) };
});

vi.mock('@laravel/echo-vue', () => ({
    echo: vi.fn(() => ({ private: echoMock.privateFn })),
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

type Person = Konventix.Community.Data.ShoutboxPresenceData;
const ada: Person = {
    ref: 'a',
    username: 'ada',
    displayName: undefined,
    status: 'online',
    checkedIn: true,
};
const bob: Person = {
    ref: 'b',
    username: 'bob',
    displayName: undefined,
    status: 'online',
    checkedIn: false,
};

function answer(status: number, body: unknown): Response {
    return {
        ok: status >= 200 && status < 300,
        status,
        json: () => Promise.resolve(body),
    } as unknown as Response;
}

const okBody = (presence: Person[], hub: Person[] = []) => ({
    leave: false,
    presence,
    hub,
    state: { notice: null, mute: null, retryAfterSeconds: null },
});

const fetchMock = vi.fn();

async function mountPresence(
    options: Partial<{
        scope: 'room' | 'hub';
        onState: (state: unknown) => void;
        onGone: () => void;
    }> = {},
) {
    vi.resetModules();
    const { useRoomPresence } = await import('./useRoomPresence');

    let api!: ReturnType<typeof useRoomPresence>;

    const app = createApp(
        defineComponent({
            setup() {
                api = useRoomPresence(
                    [],
                    { beat: '/rooms/presence', leave: '/rooms/presence' },
                    { roomId: 'room-1', ...options } as never,
                );

                return () => null;
            },
        }),
    );

    app.mount({} as never);
    await vi.advanceTimersByTimeAsync(0);

    return { api, unmount: () => app.unmount() };
}

beforeEach(() => {
    vi.useFakeTimers();
    fetchMock.mockReset();
    echoMock.listeners.clear();
    echoMock.handlers.subscribed = null;
    echoMock.privateFn.mockReset();
    echoMock.privateFn.mockImplementation((() => echoMock.channel) as never);
    vi.stubGlobal('fetch', fetchMock);
    vi.stubGlobal('document', {
        visibilityState: 'visible',
        cookie: '',
        addEventListener: vi.fn(),
        removeEventListener: vi.fn(),
    });
    vi.stubGlobal('window', {
        location: { origin: 'http://localhost' },
        addEventListener: vi.fn(),
        removeEventListener: vi.fn(),
    });
});

afterEach(() => {
    vi.useRealTimers();
    vi.unstubAllGlobals();
});

describe('the heartbeat', () => {
    it('beats on mount, shows both lists and hands the live state to the wall', async () => {
        fetchMock.mockResolvedValue(answer(200, okBody([ada], [bob])));
        const onState = vi.fn();

        const { api } = await mountPresence({ onState });

        const [url, init] = fetchMock.mock.calls[0] as [string, RequestInit];

        expect(url).toBe('/rooms/presence');
        expect(JSON.parse(String(init.body))).toEqual({
            status: 'online',
            scope: 'room',
        });
        expect(api.presence.value).toEqual([ada]);
        expect(api.hubVisitors.value).toEqual([bob]);
        expect(onState).toHaveBeenCalledWith({
            notice: null,
            mute: null,
            retryAfterSeconds: null,
        });
    });

    it('leaves on a 404, once, and stops beating', async () => {
        fetchMock.mockResolvedValue(
            answer(404, { leave: true, presence: [], hub: [], state: null }),
        );
        const onGone = vi.fn();

        await mountPresence({ onGone });
        await vi.advanceTimersByTimeAsync(180_000);

        expect(onGone).toHaveBeenCalledTimes(1);
        expect(fetchMock).toHaveBeenCalledTimes(1);
    });

    it('also leaves on a 403, and on a 200 that says leave', async () => {
        fetchMock.mockResolvedValueOnce(answer(403, {}));
        const onGone = vi.fn();

        await mountPresence({ onGone });

        expect(onGone).toHaveBeenCalledTimes(1);

        fetchMock.mockReset();
        fetchMock.mockResolvedValue(
            answer(200, { ...okBody([]), leave: true }),
        );
        const again = vi.fn();

        await mountPresence({ onGone: again });

        expect(again).toHaveBeenCalledTimes(1);
    });

    it('keeps the list on a 429 and does not leave', async () => {
        fetchMock.mockResolvedValueOnce(answer(200, okBody([ada])));
        const onGone = vi.fn();
        const { api } = await mountPresence({ onGone });

        fetchMock.mockResolvedValue(answer(429, { message: 'Too Many' }));
        await vi.advanceTimersByTimeAsync(60_000);

        expect(api.presence.value).toEqual([ada]);
        expect(onGone).not.toHaveBeenCalled();
    });
});

describe('live deltas', () => {
    it('applies a join and a leave pushed on the room channel, and stops listening on unmount without leaving the channel', async () => {
        fetchMock.mockResolvedValue(answer(200, okBody([])));
        const { api, unmount } = await mountPresence();

        expect(echoMock.privateFn).toHaveBeenCalledWith(
            'community.room.room-1',
        );

        echoMock.listeners.get('.presence.changed')?.({
            roomId: 'room-1',
            change: 'joined',
            group: 'room',
            ref: 'a',
            person: ada,
        });

        expect(api.presence.value).toEqual([ada]);

        echoMock.listeners.get('.presence.changed')?.({
            roomId: 'room-1',
            change: 'left',
            group: 'room',
            ref: 'a',
            person: null,
        });

        expect(api.presence.value).toEqual([]);

        unmount();

        expect(echoMock.channel.stopListening).toHaveBeenCalledWith(
            '.presence.changed',
            expect.any(Function),
        );
    });

    // `RoomWall` runs `useRoomWall` first, so its channel is already left when
    // this composable unmounts: asking Echo for the channel again would make
    // a fresh one that nobody leaves and whose `subscribed` beats for a ghost.
    it('stops listening on the channel it captured, without asking Echo for it again', async () => {
        fetchMock.mockResolvedValue(answer(200, okBody([])));
        const { unmount } = await mountPresence();

        // After a `leave()`, Echo hands out a brand-new channel object.
        const zombie = {
            subscribed: vi.fn(() => zombie),
            listen: vi.fn(() => zombie),
            stopListening: vi.fn(() => zombie),
        };

        echoMock.privateFn.mockImplementation((() => zombie) as never);

        unmount();

        expect(echoMock.privateFn).toHaveBeenCalledTimes(1);
        expect(zombie.subscribed).not.toHaveBeenCalled();
        expect(echoMock.channel.stopListening).toHaveBeenCalledWith(
            '.presence.changed',
            expect.any(Function),
        );
    });
});

describe('after unmount', () => {
    const posts = () =>
        fetchMock.mock.calls.filter(
            ([, init]) => (init as RequestInit).method === 'post',
        );

    it('does not beat for a subscription that confirms late', async () => {
        fetchMock.mockResolvedValue(answer(200, okBody([ada])));
        const { unmount } = await mountPresence();

        unmount();
        await vi.advanceTimersByTimeAsync(20_000);

        const before = posts().length;

        echoMock.handlers.subscribed?.();
        await vi.advanceTimersByTimeAsync(0);

        expect(posts()).toHaveLength(before);
    });

    it('drops an in-flight beat that answers after the page went away', async () => {
        let resolve!: (response: Response) => void;
        fetchMock.mockResolvedValue(answer(200, okBody([])));
        fetchMock.mockReturnValueOnce(
            new Promise<Response>((done) => {
                resolve = done;
            }),
        );
        const onState = vi.fn();
        const { api, unmount } = await mountPresence({ onState });

        unmount();
        resolve(answer(200, okBody([ada])));
        await vi.advanceTimersByTimeAsync(0);

        expect(api.presence.value).toEqual([]);
        expect(onState).not.toHaveBeenCalled();
    });

    it('never beats again, not even from the exposed beatNow()', async () => {
        fetchMock.mockResolvedValue(answer(200, okBody([ada])));
        const { api, unmount } = await mountPresence();

        unmount();

        const before = fetchMock.mock.calls.length;

        await api.beatNow();

        expect(fetchMock).toHaveBeenCalledTimes(before);
    });
});

describe('the hub list', () => {
    it('shows a person again after they leave the room when their hub join was dropped', async () => {
        fetchMock.mockResolvedValue(answer(200, okBody([], [ada])));
        const { api } = await mountPresence();

        const push = (change: string, group: string, person: Person | null) =>
            echoMock.listeners.get('.presence.changed')?.({
                roomId: 'room-1',
                change,
                group,
                ref: 'a',
                person,
            });

        push('joined', 'room', ada);

        expect(api.hubVisitors.value).toEqual([]);

        push('left', 'room', null);

        expect(api.hubVisitors.value).toEqual([ada]);
    });
});

describe('the hub scope', () => {
    it('beats with scope hub, does not subscribe to the room, and leaves with ?scope=hub', async () => {
        fetchMock.mockResolvedValue(answer(200, okBody([ada])));

        const { api, unmount } = await mountPresence({ scope: 'hub' });

        const [, init] = fetchMock.mock.calls[0] as [string, RequestInit];

        expect(JSON.parse(String(init.body))).toEqual({
            status: 'online',
            scope: 'hub',
        });
        expect(echoMock.privateFn).not.toHaveBeenCalled();
        // The hub card does not show a list; it only says "I am here".
        expect(api.presence.value).toEqual([]);

        unmount();

        const [leaveUrl, leaveInit] = fetchMock.mock.calls.at(-1) as [
            string,
            RequestInit,
        ];

        expect(leaveUrl).toContain('scope=hub');
        expect(leaveInit.method).toBe('delete');
    });
});

describe('after a dropped socket', () => {
    it('beats again when the channel re-subscribes, but not for the first subscription', async () => {
        fetchMock.mockResolvedValue(answer(200, okBody([ada])));
        await mountPresence();

        expect(fetchMock).toHaveBeenCalledTimes(1);

        // The first `subscribed` arrives right after mount: no second beat.
        await vi.advanceTimersByTimeAsync(2_000);
        echoMock.handlers.subscribed?.();
        await vi.advanceTimersByTimeAsync(0);

        expect(fetchMock).toHaveBeenCalledTimes(1);

        // A reconnect much later resyncs at once.
        await vi.advanceTimersByTimeAsync(20_000);
        echoMock.handlers.subscribed?.();
        await vi.advanceTimersByTimeAsync(0);

        expect(fetchMock).toHaveBeenCalledTimes(2);
    });
});

describe('after a 429', () => {
    it('also holds back a tab flip, then beats on the next one', async () => {
        fetchMock.mockResolvedValueOnce(answer(200, okBody([ada])));
        await mountPresence();

        const flip = (
            document.addEventListener as unknown as ReturnType<typeof vi.fn>
        ).mock.calls.find(
            ([name]) => name === 'visibilitychange',
        )?.[1] as () => void;

        fetchMock.mockResolvedValue(answer(429, {}));
        await vi.advanceTimersByTimeAsync(60_000);

        expect(fetchMock).toHaveBeenCalledTimes(2);

        await vi.advanceTimersByTimeAsync(10_000);
        flip();
        await vi.advanceTimersByTimeAsync(0);

        expect(fetchMock).toHaveBeenCalledTimes(2);

        fetchMock.mockResolvedValue(answer(200, okBody([ada])));
        await vi.advanceTimersByTimeAsync(25_000);
        flip();
        await vi.advanceTimersByTimeAsync(0);

        expect(fetchMock).toHaveBeenCalledTimes(3);
    });

    it('holds back a reconnect beat for a while, then resyncs again', async () => {
        fetchMock.mockResolvedValueOnce(answer(200, okBody([ada])));
        await mountPresence();

        fetchMock.mockResolvedValue(answer(429, {}));
        await vi.advanceTimersByTimeAsync(60_000);

        expect(fetchMock).toHaveBeenCalledTimes(2);

        await vi.advanceTimersByTimeAsync(10_000);
        echoMock.handlers.subscribed?.();
        await vi.advanceTimersByTimeAsync(0);

        expect(fetchMock).toHaveBeenCalledTimes(2);

        fetchMock.mockResolvedValue(answer(200, okBody([ada])));
        await vi.advanceTimersByTimeAsync(25_000);
        echoMock.handlers.subscribed?.();
        await vi.advanceTimersByTimeAsync(0);

        expect(fetchMock).toHaveBeenCalledTimes(3);
    });
});
