import { afterEach, describe, expect, it, vi } from 'vitest';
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

        const off = closeOnNavigate(router, { isOpen: () => true, close });
        off();
        fireNavigate();

        expect(close).not.toHaveBeenCalled();
    });
});
