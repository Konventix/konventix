/**
 * Keeps an error page or a foreign page from replacing the door's saved shell
 * (#669).
 *
 * The worker serves /entrance with Workbox's NetworkFirst, which counts any
 * answer as success: a gateway's "404 page not found" (tablet off the VPN), a
 * 503 or a venue Wi-Fi login page would replace a working door, and would then
 * be cached over it. These two plugin hooks are attached to that route in
 * `vite.config.ts`:
 *
 * - `fetchDidSucceed` runs on every network answer. A genuine shell passes. Anything else counts
 *   as "no network" and the saved copy is used, but only if there is one. With nothing saved
 *   the network's answer stays visible, so a first visit is never broken.
 * - `cacheWillUpdate` writes only a genuine shell into the cache, which is
 *   what stops a foreign page from poisoning the door until the next good load.
 *
 * "Genuine" is status 200, HTML, not redirected, and carrying the marker meta
 * tag that `entrance/client.blade.php` renders. Not detectable: a proxy that
 * lets the real shell through unchanged but serves other content at other
 * URLs, or a stale but genuine copy from an intermediary. A login page that
 * copies the marker would pass too, which nothing on the way can rule out.
 *
 * Workbox's generateSW serialises plugins as source text into the worker:
 * every function here must be self-contained (no imports, no outer
 * constants, no helpers shared between the hooks), which is why the check is
 * written out twice. They are arrow properties because the serialiser writes
 * a method shorthand out as invalid syntax (`async name: async name(...)`). The unit tests call the hooks as they are.
 */

/** Rendered by `entrance/client.blade.php`; the guard looks for it in the body. */
export const SHELL_MARKER = 'konventix-entrance-shell';

/** The cache `vite.config.ts` gives the shell route. */
export const SHELL_CACHE = 'entrance-shell';

type GuardArgs = { request: Request; response: Response };

export const shellGuard = {
    fetchDidSucceed: async ({
        request,
        response,
    }: GuardArgs): Promise<Response> => {
        let genuine = false;

        try {
            genuine =
                response.status === 200 &&
                response.type !== 'opaque' &&
                response.type !== 'opaqueredirect' &&
                !response.redirected &&
                (response.headers.get('content-type') ?? '').includes(
                    'text/html',
                ) &&
                (await response.clone().text()).includes(
                    '<meta name="konventix-entrance-shell"',
                );
        } catch {
            genuine = false;
        }

        if (genuine) {
            return response;
        }

        const cache = await caches.open('entrance-shell');
        const saved = await cache.match(request, { ignoreSearch: true });

        if (saved) {
            // Throwing is how a plugin tells NetworkFirst that the network
            // failed: it then answers from the saved copy.
            throw new Error('entrance shell: not the app, using saved copy');
        }

        return response;
    },

    cacheWillUpdate: async ({
        response,
    }: {
        response: Response;
    }): Promise<Response | null> => {
        try {
            const genuine =
                response.status === 200 &&
                response.type !== 'opaque' &&
                response.type !== 'opaqueredirect' &&
                !response.redirected &&
                (response.headers.get('content-type') ?? '').includes(
                    'text/html',
                ) &&
                (await response.clone().text()).includes(
                    '<meta name="konventix-entrance-shell"',
                );

            return genuine ? response : null;
        } catch {
            return null;
        }
    },
};
