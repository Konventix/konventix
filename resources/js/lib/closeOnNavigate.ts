/**
 * A router with Inertia's `on('navigate', …)` shape — the real
 * `router` from `@inertiajs/vue3`, or a stub in a test.
 */
type NavigateRouter = {
    on(event: 'navigate', callback: () => void): () => void;
};

type CloseOnNavigateOptions = {
    /** Whether the menu is open right now, read at navigation time. */
    isOpen: () => boolean;
    close: () => void;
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
 * `close()` always runs; the focus move to `#main-content` (`.ai/rules/js.md`)
 * runs only when `isOpen()` was true at the moment the visit landed, guarded
 * for SSR. Both shells register this handler unconditionally for every
 * navigation on the page — a desktop visitor with the menu never open must
 * not have their focus wrenched onto `#main-content` on every visit, only a
 * visitor whose open menu this handler is actually closing.
 *
 * Returns the `router.on` cleanup, for `onUnmounted`.
 */
export function closeOnNavigate(
    router: NavigateRouter,
    { isOpen, close }: CloseOnNavigateOptions,
): () => void {
    return router.on('navigate', () => {
        const wasOpen = isOpen();

        close();

        if (wasOpen && typeof document !== 'undefined') {
            document.getElementById('main-content')?.focus();
        }
    });
}
