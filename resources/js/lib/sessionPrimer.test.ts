import type { HttpRequestConfig } from '@inertiajs/core';
import { describe, expect, it, vi } from 'vitest';
import { needsSession, sessionPrimer } from './sessionPrimer';

const post: HttpRequestConfig = { method: 'post', url: '/cookie-preferences' };

describe('sessionPrimer', () => {
    it('starts a session before a write that has no XSRF token', async () => {
        const start = vi.fn(() => Promise.resolve());
        const handler = sessionPrimer('/session/start', () => null, start);

        await expect(handler(post)).resolves.toBe(post);
        expect(start).toHaveBeenCalledWith('/session/start');
    });

    it('leaves reads and visitors with a token alone', async () => {
        const start = vi.fn(() => Promise.resolve());

        await sessionPrimer(
            '/s',
            () => null,
            start,
        )({ method: 'get', url: '/news' });
        await sessionPrimer('/s', () => 'token', start)(post);

        expect(start).not.toHaveBeenCalled();
    });

    it('shares one request between concurrent writes and still sends them when it fails', async () => {
        const start = vi.fn(() => Promise.reject(new Error('offline')));
        const handler = sessionPrimer('/s', () => null, start);

        await Promise.all([handler(post), handler(post)]);

        expect(start).toHaveBeenCalledTimes(1);
    });

    it('treats every method but GET as a write', () => {
        expect(needsSession('PUT', () => null)).toBe(true);
        expect(needsSession('delete', () => null)).toBe(true);
        expect(needsSession('GET', () => null)).toBe(false);
    });
});
