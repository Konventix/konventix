import type { HttpRequestConfig } from '@inertiajs/core';
import { readCookie } from '@/lib/cookiePreferences';

/**
 * A page from the guest page cache (spec 0.24.0 §4b) reaches its guest with
 * no session and no `XSRF-TOKEN` cookie, and the shell on every page holds
 * forms a guest may post — the cookie settings, a support request. Posted
 * like that, Laravel answers 419: the token belongs to no session.
 *
 * So before a write that has no token to send, ask the server for a session
 * once (`platform.session.start`, which sets both cookies on an empty
 * answer); Inertia's client reads the cookie only after its request handlers
 * have run, so the write that follows carries the fresh token. A visitor who
 * already has a session never makes the extra request.
 */
export function needsSession(
    method: string,
    cookie: (name: string) => string | null,
): boolean {
    return method.toLowerCase() !== 'get' && cookie('XSRF-TOKEN') === null;
}

/**
 * The request handler for `http.onRequest()`. `start` fetches the session;
 * concurrent writes share one fetch.
 */
export function sessionPrimer(
    sessionUrl: string,
    cookie: (name: string) => string | null = readCookie,
    start: (url: string) => Promise<unknown> = (url) =>
        fetch(url, {
            credentials: 'same-origin',
            headers: { Accept: 'application/json' },
        }),
): (config: HttpRequestConfig) => Promise<HttpRequestConfig> {
    let pending: Promise<unknown> | null = null;

    return async (config) => {
        if (!needsSession(config.method, cookie)) {
            return config;
        }

        pending ??= start(sessionUrl)
            .catch(() => undefined)
            .finally(() => {
                pending = null;
            });

        await pending;

        return config;
    };
}
