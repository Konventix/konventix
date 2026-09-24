/**
 * A router with Inertia's `on('navigate', …)` shape — the real
 * `router` from `@inertiajs/vue3`, or a stub in a test.
 */
type NavigateRouter = {
    on(event: 'navigate', callback: () => void): () => void;
};

/**
 * Both persistent shells (AppTopbar's mobile drawer, AdminSidebar's mobile
 * sheet) stay mounted across Inertia visits (`resources/js/app.ts`), so an
 * open mobile menu survives navigation unless something closes it.
 *
 * Registers on `navigate` — fired once a visit has landed — rather than
 * `start`, which also fires for a visit that gets cancelled before it lands,
 * which would close the menu under a visitor who never actually left.
 *
 * `close()` runs first, then, guarded for SSR, focus moves to the page's
 * `#main-content` landmark (`.ai/rules/js.md`: a client-side navigation
 * always ends with focus there) — a closed menu would otherwise leave focus
 * on a control that just vanished.
 *
 * Returns the `router.on` cleanup, for `onUnmounted`.
 */
export function closeOnNavigate(
    router: NavigateRouter,
    close: () => void,
): () => void {
    return router.on('navigate', () => {
        close();

        if (typeof document !== 'undefined') {
            document.getElementById('main-content')?.focus();
        }
    });
}
