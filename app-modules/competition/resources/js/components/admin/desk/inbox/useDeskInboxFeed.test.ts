// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, h } from 'vue';
import { COALESCE_MS, useDeskInboxFeed } from './useDeskInboxFeed';

/**
 * Spec A7.2 on event day: many pings a second must not become many requests.
 * Pings, a subscription and a refocus coalesce into one refetch, a request
 * that starts aborts the one in flight, the 15 s poll runs regardless, and
 * leaving the page leaves the channel, clears the timers and removes the
 * listeners.
 */
const echoMock = vi.hoisted(() => ({
    onPing: null as null | ((ping: unknown) => void),
    onSubscribed: null as null | (() => void),
    leave: vi.fn(),
    stopWatching: vi.fn(),
}));

vi.mock('@laravel/echo-vue', () => ({
    echo: () => {
        const channel = {
            subscribed: (callback: () => void) => {
                echoMock.onSubscribed = callback;

                return channel;
            },
            error: () => channel,
            listen: (_event: string, handler: (ping: unknown) => void) => {
                echoMock.onPing = handler;

                return channel;
            },
        };

        return {
            connectionStatus: () => 'connected',
            connector: { onConnectionChange: () => echoMock.stopWatching },
            private: () => channel,
            leave: echoMock.leave,
        };
    },
}));

vi.mock('@/routes/admin/competitions', () => ({
    chatData: (id: string) => ({ url: `/admin/competitions/${id}/chat/data` }),
}));

const inbox = {
    competitionId: 'c1',
    name: 'CS2 Open',
    canRecord: true,
    canOpenDesk: true,
    rooms: [],
};

const fetchMock = vi.fn<typeof fetch>();
const pings: Array<{ roomId: string }> = [];

function mountFeed() {
    return mount(
        defineComponent({
            setup() {
                const feed = useDeskInboxFeed(inbox, (ping) =>
                    pings.push(ping as { roomId: string }),
                );

                return () => h('p', feed.live.value ? 'live' : 'polling');
            },
        }),
    );
}

function ping(roomId = 'r1'): void {
    echoMock.onPing?.({ roomId, kind: 'match', subjectId: 'm1', at: 'x' });
}

describe('useDeskInboxFeed', () => {
    beforeEach(() => {
        vi.useFakeTimers();
        vi.stubGlobal('fetch', fetchMock);
        fetchMock.mockReset();
        fetchMock.mockResolvedValue({
            ok: true,
            json: () => Promise.resolve(inbox),
        } as unknown as Response);
        echoMock.leave.mockClear();
        echoMock.stopWatching.mockClear();
        pings.length = 0;
    });

    afterEach(() => {
        vi.useRealTimers();
        vi.unstubAllGlobals();
    });

    it('turns ten pings within a second into two fetches: the first at once, one more after the window', async () => {
        const wrapper = mountFeed();

        for (let index = 0; index < 10; index++) {
            ping();
            await vi.advanceTimersByTimeAsync(100);
        }

        expect(fetchMock).toHaveBeenCalledTimes(1);
        expect(pings).toHaveLength(10);

        await vi.advanceTimersByTimeAsync(COALESCE_MS);

        expect(fetchMock).toHaveBeenCalledTimes(2);

        wrapper.unmount();
    });

    it('keeps refreshing under a steady stream of pings, about one fetch per window, not none and not one per ping', async () => {
        const wrapper = mountFeed();

        // 60 pings, one every 100 ms, over 6 seconds.
        for (let index = 0; index < 60; index++) {
            ping();
            await vi.advanceTimersByTimeAsync(100);
        }

        await vi.advanceTimersByTimeAsync(COALESCE_MS);

        expect(fetchMock.mock.calls.length).toBeGreaterThanOrEqual(4);
        expect(fetchMock.mock.calls.length).toBeLessThanOrEqual(6);

        wrapper.unmount();
    });

    it('aborts a request still in flight when the next one starts', async () => {
        fetchMock.mockImplementation(
            () => new Promise<Response>(() => undefined),
        );
        const wrapper = mountFeed();

        ping();
        await vi.advanceTimersByTimeAsync(COALESCE_MS);
        const first = fetchMock.mock.calls[0]![1]!.signal as AbortSignal;
        expect(first.aborted).toBe(false);

        ping();
        await vi.advanceTimersByTimeAsync(COALESCE_MS);

        expect(fetchMock).toHaveBeenCalledTimes(2);
        expect(first.aborted).toBe(true);
        expect(
            (fetchMock.mock.calls[1]![1]!.signal as AbortSignal).aborted,
        ).toBe(false);

        wrapper.unmount();
    });

    it('polls every 15 seconds without any ping', async () => {
        const wrapper = mountFeed();

        await vi.advanceTimersByTimeAsync(15_000);
        expect(fetchMock).toHaveBeenCalledTimes(1);

        await vi.advanceTimersByTimeAsync(15_000);
        expect(fetchMock).toHaveBeenCalledTimes(2);

        wrapper.unmount();
    });

    it('refetches at once, and once more after the window, when the window is focused and the tab shown again', async () => {
        const wrapper = mountFeed();
        Object.defineProperty(document, 'visibilityState', {
            configurable: true,
            value: 'visible',
        });

        window.dispatchEvent(new Event('focus'));
        document.dispatchEvent(new Event('visibilitychange'));
        expect(fetchMock).toHaveBeenCalledTimes(1);

        await vi.advanceTimersByTimeAsync(COALESCE_MS);

        expect(fetchMock).toHaveBeenCalledTimes(2);

        wrapper.unmount();
    });

    it('does not refetch for a tab that went hidden', async () => {
        const wrapper = mountFeed();
        Object.defineProperty(document, 'visibilityState', {
            configurable: true,
            value: 'hidden',
        });

        document.dispatchEvent(new Event('visibilitychange'));
        await vi.advanceTimersByTimeAsync(COALESCE_MS);

        expect(fetchMock).not.toHaveBeenCalled();

        wrapper.unmount();
    });

    it('refetches once when the channel is subscribed', async () => {
        const wrapper = mountFeed();

        echoMock.onSubscribed?.();
        await vi.advanceTimersByTimeAsync(COALESCE_MS);

        expect(fetchMock).toHaveBeenCalledTimes(1);

        wrapper.unmount();
    });

    it('leaves the channel, stops the poll and the listeners and drops a pending refetch on unmount', async () => {
        const wrapper = mountFeed();
        Object.defineProperty(document, 'visibilityState', {
            configurable: true,
            value: 'visible',
        });
        // The first asks at once; the second waits for the window.
        ping();
        ping();
        expect(fetchMock).toHaveBeenCalledTimes(1);

        wrapper.unmount();

        expect(echoMock.leave).toHaveBeenCalledWith('competition-desk.c1');
        expect(echoMock.stopWatching).toHaveBeenCalledTimes(1);

        window.dispatchEvent(new Event('focus'));
        document.dispatchEvent(new Event('visibilitychange'));
        await vi.advanceTimersByTimeAsync(60_000);

        expect(fetchMock).toHaveBeenCalledTimes(1);
    });
});
