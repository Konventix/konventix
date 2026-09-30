import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { EntranceApi } from './sync';

describe('EntranceApi request timeout', () => {
    beforeEach(() => {
        vi.useFakeTimers();
    });

    afterEach(() => {
        vi.useRealTimers();
        vi.unstubAllGlobals();
    });

    it('aborts a request that has not answered after 15 seconds', async () => {
        let signal: AbortSignal | undefined;

        vi.stubGlobal(
            'fetch',
            vi.fn((_url: string, init: RequestInit) => {
                signal = init.signal ?? undefined;

                return new Promise((_resolve, reject) => {
                    signal?.addEventListener('abort', () =>
                        reject(new DOMException('aborted', 'AbortError')),
                    );
                });
            }),
        );

        const outcome = new EntranceApi('https://x.test', 't')
            .signingKeys()
            .then(
                () => 'resolved',
                (error: Error) => error.name,
            );

        await vi.advanceTimersByTimeAsync(14_999);
        expect(signal?.aborted).toBe(false);

        await vi.advanceTimersByTimeAsync(1);
        expect(signal?.aborted).toBe(true);
        expect(await outcome).toBe('AbortError');
    });

    it('clears its timer once the request has completed', async () => {
        vi.stubGlobal(
            'fetch',
            vi.fn(async () => new Response(JSON.stringify({ keys: [] }))),
        );

        await new EntranceApi('https://x.test', 't').signingKeys();

        expect(vi.getTimerCount()).toBe(0);
    });

    it('clears its timer when the request fails', async () => {
        vi.stubGlobal(
            'fetch',
            vi.fn(async () => Promise.reject(new TypeError('offline'))),
        );

        await expect(
            new EntranceApi('https://x.test', 't').signingKeys(),
        ).rejects.toThrow('offline');

        expect(vi.getTimerCount()).toBe(0);
    });

    it('aborts when the headers arrive but the body never finishes', async () => {
        let signal: AbortSignal | undefined;

        vi.stubGlobal(
            'fetch',
            vi.fn(async (_url: string, init: RequestInit) => {
                signal = init.signal ?? undefined;

                return {
                    status: 200,
                    ok: true,
                    json: () =>
                        new Promise((_resolve, reject) => {
                            signal?.addEventListener('abort', () =>
                                reject(
                                    new DOMException('aborted', 'AbortError'),
                                ),
                            );
                        }),
                } as unknown as Response;
            }),
        );

        const outcome = new EntranceApi('https://x.test', 't')
            .signingKeys()
            .then(
                () => 'resolved',
                (error: Error) => error.name,
            );

        await vi.advanceTimersByTimeAsync(15_000);

        expect(signal?.aborted).toBe(true);
        expect(await outcome).toBe('AbortError');
        expect(vi.getTimerCount()).toBe(0);
    });
});
