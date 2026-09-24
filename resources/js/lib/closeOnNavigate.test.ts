import { afterEach, describe, expect, it, vi } from 'vitest';
import { nextTick } from 'vue';
import { closeOnNavigate } from './closeOnNavigate';

/**
 * A minimal stand-in for `router` from `@inertiajs/vue3`: captures the
 * `navigate` callback so the test can fire it directly, the way Inertia
 * would once a visit has landed.
 */
function fakeRouter() {
    let navigateHandler: (() => void) | undefined;

    const on = vi.fn((event: string, callback: () => void) => {
        if (event === 'navigate') {
            navigateHandler = callback;
        }

        return () => {
            navigateHandler = undefined;
        };
    });

    return {
        router: { on },
        fireNavigate: () => navigateHandler?.(),
    };
}

function stubMainContent() {
    const mainContent = { focus: vi.fn() };
    vi.stubGlobal('document', {
        getElementById: (id: string) =>
            id === 'main-content' ? mainContent : null,
    });

    return mainContent;
}

describe('closeOnNavigate', () => {
    afterEach(() => {
        vi.unstubAllGlobals();
    });

    it('registers on navigate, the event a landed visit fires', () => {
        const { router } = fakeRouter();

        closeOnNavigate(router, { isOpen: () => true, close: () => {} });

        expect(router.on).toHaveBeenCalledWith(
            'navigate',
            expect.any(Function),
        );
        expect(router.on).not.toHaveBeenCalledWith(
            'start',
            expect.any(Function),
        );
    });

    it('closes the menu once a visit lands', () => {
        const { router, fireNavigate } = fakeRouter();
        const close = vi.fn();

        closeOnNavigate(router, { isOpen: () => true, close });
        fireNavigate();

        expect(close).toHaveBeenCalledOnce();
    });

    it('closes even when the menu was already closed (idempotent)', () => {
        const { router, fireNavigate } = fakeRouter();
        const close = vi.fn();

        closeOnNavigate(router, { isOpen: () => false, close });
        fireNavigate();

        expect(close).toHaveBeenCalledOnce();
    });

    it('closeFromTap: a tap that goes on to navigate moves focus exactly once (#343 I1)', async () => {
        const mainContent = stubMainContent();
        const { router, fireNavigate } = fakeRouter();
        // Mirrors the real call sites: `isOpen`/`close` read and write the
        // same piece of state (`mobileMenuOpen.value`, `openMobile.value`),
        // so once `closeFromTap` has closed the menu, `navigate`'s own
        // `isOpen()` read — for a content link navigating away while the
        // menu was open, the *other* path to this handler — sees it closed.
        let open = true;
        const close = vi.fn(() => {
            open = false;
        });

        const { closeFromTap } = closeOnNavigate(router, {
            isOpen: () => open,
            close,
        });

        // The tap: menu closes synchronously, same as before.
        closeFromTap();
        expect(close).toHaveBeenCalledOnce();

        // The visit lands later (`navigate` needs a request round trip,
        // which always outlasts a `nextTick`), so the pending-focus flag is
        // already consumed by then — `navigate`'s own `close()` still runs,
        // but it must not focus a second time.
        await nextTick();
        fireNavigate();

        expect(mainContent.focus).toHaveBeenCalledOnce();
    });

    it('closeFromTap: a tap on the active item, which fires no navigate, still moves focus on next tick', async () => {
        const mainContent = stubMainContent();
        const { router } = fakeRouter();
        const close = vi.fn();

        const { closeFromTap } = closeOnNavigate(router, {
            isOpen: () => true,
            close,
        });

        closeFromTap();

        // Inertia forces `replace` and skips `navigate` entirely for a
        // same-URL visit, so nothing but the `nextTick` fallback ever runs.
        expect(mainContent.focus).not.toHaveBeenCalled();

        await nextTick();

        expect(mainContent.focus).toHaveBeenCalledOnce();
    });

    it('moves focus to #main-content when the menu was open', () => {
        const mainContent = stubMainContent();
        const { router, fireNavigate } = fakeRouter();

        closeOnNavigate(router, { isOpen: () => true, close: () => {} });
        fireNavigate();

        expect(mainContent.focus).toHaveBeenCalledOnce();
    });

    it('does not move focus when the menu was already closed', () => {
        const mainContent = stubMainContent();
        const { router, fireNavigate } = fakeRouter();

        closeOnNavigate(router, { isOpen: () => false, close: () => {} });
        fireNavigate();

        expect(mainContent.focus).not.toHaveBeenCalled();
    });

    it('does nothing when #main-content is absent from the page', () => {
        vi.stubGlobal('document', {
            getElementById: () => null,
        });
        const { router, fireNavigate } = fakeRouter();
        const close = vi.fn();

        expect(() => {
            closeOnNavigate(router, { isOpen: () => true, close });
            fireNavigate();
        }).not.toThrow();
        expect(close).toHaveBeenCalledOnce();
    });

    it('is safe during SSR, where there is no document at all', () => {
        vi.stubGlobal('document', undefined);
        const { router, fireNavigate } = fakeRouter();
        const close = vi.fn();

        expect(() => {
            closeOnNavigate(router, { isOpen: () => true, close });
            fireNavigate();
        }).not.toThrow();
        expect(close).toHaveBeenCalledOnce();
    });

    it('the returned cleanup stops the handler from firing again', () => {
        const { router, fireNavigate } = fakeRouter();
        const close = vi.fn();

        const { off } = closeOnNavigate(router, { isOpen: () => true, close });
        off();
        fireNavigate();

        expect(close).not.toHaveBeenCalled();
    });
});
