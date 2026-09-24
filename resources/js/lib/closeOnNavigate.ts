import { nextTick } from 'vue';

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

type CloseHandlers = {
    /** The `router.on` cleanup, for `onUnmounted`. */
    off: () => void;
    /**
     * For a tap on a menu item, wired to `@click`/`@close`/`@activate`
     * instead of setting the menu's own `open` flag directly. Most taps
     * navigate — a visit that lands fires `navigate`, which already closes
     * the menu — but a tap on the *currently active* item never does
     * (Inertia forces `replace` and skips `navigate` for a same-URL visit,
     * `AdminNavLink`'s and `AdminFavoritesNav`'s own `activate` emits exist
     * for exactly that gap, `.ai/rules/js.md`). `closeFromTap` closes the
     * menu immediately either way and arms a pending-focus flag; whichever
     * comes first — the `navigate` handler below, for a real visit, or the
     * `nextTick` fallback here, for the no-navigate case — consumes the
     * flag and moves focus, so the two paths can never both fire.
     */
    closeFromTap: () => void;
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
 * runs only when `isOpen()` was true at the moment the visit landed, or when
 * `closeFromTap()`'s pending-focus flag is still armed, guarded for SSR.
 * Both shells register this handler unconditionally for every navigation on
 * the page — a desktop visitor with the menu never open must not have their
 * focus wrenched onto `#main-content` on every visit, only a visitor whose
 * open menu this handler is actually closing, or whose tap on a menu item
 * `closeFromTap` closed.
 *
 * Returns `{ off, closeFromTap }`; `off` is the `router.on` cleanup.
 */
export function closeOnNavigate(
    router: NavigateRouter,
    { isOpen, close }: CloseOnNavigateOptions,
): CloseHandlers {
    let pendingFocus = false;

    function focusMainContent(): void {
        if (typeof document !== 'undefined') {
            document.getElementById('main-content')?.focus();
        }
    }

    const off = router.on('navigate', () => {
        const wasOpen = isOpen();

        close();

        if (pendingFocus) {
            pendingFocus = false;
            focusMainContent();
        } else if (wasOpen) {
            focusMainContent();
        }
    });

    function closeFromTap(): void {
        close();
        pendingFocus = true;

        // A visit's `navigate` needs at least one macrotask (the request
        // itself); a tap on the already-active item never sends one at all.
        // Either way, this microtask runs first — consuming the flag here
        // for the no-navigate case, and leaving it consumed (a no-op) for
        // `navigate` to find when a real visit lands.
        void nextTick(() => {
            if (pendingFocus) {
                pendingFocus = false;
                focusMainContent();
            }
        });
    }

    return { off, closeFromTap };
}
