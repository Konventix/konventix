/** What warming the shell needs of the browser (a fake fits in tests). */
export type ShellWarmEnvironment = {
    container: Pick<
        ServiceWorkerContainer,
        'controller' | 'addEventListener' | 'removeEventListener'
    >;
    fetch: (url: string) => Promise<unknown>;
};

export const SHELL_URL = '/entrance';

/**
 * Puts the door's shell into the worker's cache as soon as a worker controls
 * this page (#392). The shell is a Laravel view, so it is cached at runtime by
 * the worker's NetworkFirst route, and only a request that passes through the
 * worker lands there. On the very first visit the page was loaded before any
 * worker existed: once the new worker claims it (`clientsClaim`), one fetch
 * of /entrance goes through the worker and the next boot works offline. On
 * every later visit the page is already controlled and the fetch simply
 * refreshes the cached copy. Failures are silent — offline there is nothing
 * to refresh, and the cached copy stays.
 */
export function warmShellCache(env: ShellWarmEnvironment): void {
    const warm = (): void => {
        void env.fetch(SHELL_URL).catch(() => undefined);
    };

    if (env.container.controller) {
        warm();

        return;
    }

    const onControllerChange = (): void => {
        env.container.removeEventListener(
            'controllerchange',
            onControllerChange,
        );
        warm();
    };

    env.container.addEventListener('controllerchange', onControllerChange);
}
