import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { shellGuard } from './shellGuard';

const SHELL =
    '<!DOCTYPE html><html><head><meta name="konventix-entrance-shell" content="1"></head><body><div id="entrance"></div></body></html>';

function html(body: string, status = 200): Response {
    return new Response(body, {
        status,
        headers: { 'content-type': 'text/html; charset=utf-8' },
    });
}

function stubCache(saved: Response | undefined): void {
    vi.stubGlobal('caches', {
        open: async () => ({ match: async () => saved }),
    });
}

const request = new Request('https://door.test/entrance');

describe('shellGuard', () => {
    beforeEach(() => stubCache(html(SHELL)));
    afterEach(() => vi.unstubAllGlobals());

    it('lets the real shell through and saves it', async () => {
        const response = html(SHELL);

        expect(await shellGuard.fetchDidSucceed({ request, response })).toBe(
            response,
        );
        expect(await shellGuard.cacheWillUpdate({ response })).toBe(response);
    });

    it.each([404, 500, 503])(
        'uses the saved copy for a %i and never saves it',
        async (status) => {
            const response = html(SHELL, status);

            await expect(
                shellGuard.fetchDidSucceed({ request, response }),
            ).rejects.toThrow();
            expect(await shellGuard.cacheWillUpdate({ response })).toBeNull();
        },
    );

    it('treats a 200 without the marker (a login page) as no network', async () => {
        const response = html('<html><body>Log in to the Wi-Fi</body></html>');

        await expect(
            shellGuard.fetchDidSucceed({ request, response }),
        ).rejects.toThrow();
        expect(await shellGuard.cacheWillUpdate({ response })).toBeNull();
    });

    it('does not trust the marker in a non-HTML answer', async () => {
        const response = new Response(SHELL, {
            headers: { 'content-type': 'application/json' },
        });

        expect(await shellGuard.cacheWillUpdate({ response })).toBeNull();
    });

    it('treats a followed redirect as foreign', async () => {
        const response = html(SHELL);
        Object.defineProperty(response, 'redirected', { value: true });

        expect(await shellGuard.cacheWillUpdate({ response })).toBeNull();
    });

    it('treats an opaque redirect (status 0) as foreign', async () => {
        const response = {
            status: 0,
            type: 'opaqueredirect',
            redirected: false,
            headers: new Headers(),
            clone() {
                return this;
            },
            text: async () => '',
        } as unknown as Response;

        await expect(
            shellGuard.fetchDidSucceed({ request, response }),
        ).rejects.toThrow();
        expect(await shellGuard.cacheWillUpdate({ response })).toBeNull();
    });

    it('keeps the network answer visible when nothing is saved yet', async () => {
        stubCache(undefined);
        const response = html('404 page not found', 404);

        expect(await shellGuard.fetchDidSucceed({ request, response })).toBe(
            response,
        );
        // ...but it is still not saved.
        expect(await shellGuard.cacheWillUpdate({ response })).toBeNull();
    });

    it('leaves the body readable for the page after checking it', async () => {
        const response = html(SHELL);
        await shellGuard.fetchDidSucceed({ request, response });

        expect(await response.text()).toBe(SHELL);
    });
});
