import { describe, expect, it, vi } from 'vitest';
import { keepAwake, keepAwakeWhileVisible } from './wakelock';

function fakeNavigator() {
    const sentinel = { release: vi.fn(async () => undefined) };
    const request = vi.fn(async () => sentinel);

    return { sentinel, request, nav: { wakeLock: { request } } as never };
}

describe('keepAwake', () => {
    it('acquires once and releases the sentinel', async () => {
        const { nav, request, sentinel } = fakeNavigator();
        const lock = keepAwake(nav);

        expect(await lock.acquire()).toBe(true);
        expect(await lock.acquire()).toBe(true);
        expect(request).toHaveBeenCalledTimes(1);

        await lock.release();
        expect(sentinel.release).toHaveBeenCalledTimes(1);
    });

    it('re-acquires after a release (the browser drops it when the tab hides)', async () => {
        const { nav, request } = fakeNavigator();
        const lock = keepAwake(nav);

        await lock.acquire();
        await lock.release();
        await lock.acquire();

        expect(request).toHaveBeenCalledTimes(2);
    });

    it('re-acquires after the browser released the sentinel itself', async () => {
        const listeners: Array<() => void> = [];
        const sentinel = {
            release: vi.fn(async () => undefined),
            addEventListener: (_: string, fn: () => void) => listeners.push(fn),
        };
        const request = vi.fn(async () => sentinel);
        const lock = keepAwake({ wakeLock: { request } } as never);

        await lock.acquire();
        listeners.forEach((fn) => fn());
        await lock.acquire();

        expect(request).toHaveBeenCalledTimes(2);
    });

    it('shares one request between concurrent acquires', async () => {
        const { nav, request } = fakeNavigator();
        const lock = keepAwake(nav);

        expect(await Promise.all([lock.acquire(), lock.acquire()])).toEqual([
            true,
            true,
        ]);
        expect(request).toHaveBeenCalledTimes(1);
    });

    it('drops a lock that arrives after release() was called', async () => {
        const sentinel = { release: vi.fn(async () => undefined) };
        let resolve!: (s: typeof sentinel) => void;
        const request = vi.fn(
            () => new Promise<typeof sentinel>((r) => (resolve = r)),
        );
        const lock = keepAwake({ wakeLock: { request } } as never);

        const acquiring = lock.acquire();
        await lock.release();
        resolve(sentinel);

        expect(await acquiring).toBe(false);
        expect(sentinel.release).toHaveBeenCalledTimes(1);
    });

    it('reports false, without throwing, when the API is missing or refuses', async () => {
        expect(await keepAwake({} as never).acquire()).toBe(false);

        const refusing = {
            wakeLock: {
                request: vi.fn(async () => {
                    throw new Error('battery');
                }),
            },
        };
        expect(await keepAwake(refusing as never).acquire()).toBe(false);
    });
});

describe('keepAwakeWhileVisible', () => {
    it('acquires now and again when the page becomes visible; stops on cleanup', async () => {
        const doc = new EventTarget() as EventTarget & {
            visibilityState: string;
        };
        doc.visibilityState = 'visible';
        const lock = {
            acquire: vi.fn(async () => true),
            release: vi.fn(async () => undefined),
        };

        const stop = keepAwakeWhileVisible(lock, doc as never);
        expect(lock.acquire).toHaveBeenCalledTimes(1);

        doc.visibilityState = 'hidden';
        doc.dispatchEvent(new Event('visibilitychange'));
        expect(lock.acquire).toHaveBeenCalledTimes(1);

        doc.visibilityState = 'visible';
        doc.dispatchEvent(new Event('visibilitychange'));
        expect(lock.acquire).toHaveBeenCalledTimes(2);

        stop();
        expect(lock.release).toHaveBeenCalledTimes(1);
        doc.dispatchEvent(new Event('visibilitychange'));
        expect(lock.acquire).toHaveBeenCalledTimes(2);
    });
});
