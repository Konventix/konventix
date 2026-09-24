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

describe('closeOnNavigate', () => {
    afterEach(() => {
        vi.unstubAllGlobals();
    });

    it('registers on navigate, the event a landed visit fires', () => {
        const { router } = fakeRouter();

        closeOnNavigate(router, () => {});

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

        closeOnNavigate(router, close);
        fireNavigate();

        expect(close).toHaveBeenCalledOnce();
    });

    it('moves focus to #main-content when it is present', () => {
        const mainContent = { focus: vi.fn() };
        vi.stubGlobal('document', {
            getElementById: (id: string) =>
                id === 'main-content' ? mainContent : null,
        });
        const { router, fireNavigate } = fakeRouter();

        closeOnNavigate(router, () => {});
        fireNavigate();

        expect(mainContent.focus).toHaveBeenCalledOnce();
    });

    it('does nothing when #main-content is absent from the page', () => {
        vi.stubGlobal('document', {
            getElementById: () => null,
        });
        const { router, fireNavigate } = fakeRouter();
        const close = vi.fn();

        expect(() => {
            closeOnNavigate(router, close);
            fireNavigate();
        }).not.toThrow();
        expect(close).toHaveBeenCalledOnce();
    });

    it('is safe during SSR, where there is no document at all', () => {
        vi.stubGlobal('document', undefined);
        const { router, fireNavigate } = fakeRouter();
        const close = vi.fn();

        expect(() => {
            closeOnNavigate(router, close);
            fireNavigate();
        }).not.toThrow();
        expect(close).toHaveBeenCalledOnce();
    });

    it('the returned cleanup stops the handler from firing again', () => {
        const { router, fireNavigate } = fakeRouter();
        const close = vi.fn();

        const off = closeOnNavigate(router, close);
        off();
        fireNavigate();

        expect(close).not.toHaveBeenCalled();
    });
});
