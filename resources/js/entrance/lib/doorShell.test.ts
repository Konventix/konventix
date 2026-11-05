import { describe, expect, it, vi } from 'vitest';
import { blockPullToRefresh, holdBackButton } from './doorShell';

function fakeWindow(hash = '') {
    const target = new EventTarget();
    const pushState = vi.fn();
    const win = {
        addEventListener: target.addEventListener.bind(target),
        removeEventListener: target.removeEventListener.bind(target),
        history: { pushState },
        location: { hash },
    };

    return {
        pushState,
        location: win.location,
        win: win as never,
        fire: (type: string) => target.dispatchEvent(new Event(type)),
    };
}

describe('blockPullToRefresh', () => {
    it('switches overscroll off on the root element', () => {
        const root = { style: {} as CSSStyleDeclaration };

        blockPullToRefresh(root);

        expect(root.style.overscrollBehavior).toBe('none');
    });
});

describe('holdBackButton', () => {
    it('keeps a spare entry on top at start and after every Back', () => {
        const { win, pushState, fire } = fakeWindow();

        holdBackButton(win);
        expect(pushState).toHaveBeenCalledTimes(1);

        fire('popstate');
        fire('popstate');
        expect(pushState).toHaveBeenCalledTimes(3);
    });

    it.each(['pointerup', 'keyup'])(
        'pushes once more on the first %s, for browsers that skip untouched entries',
        (gesture) => {
            const { win, pushState, fire } = fakeWindow();

            holdBackButton(win);
            fire(gesture);
            fire(gesture);
            fire('pointerup');
            fire('keyup');

            expect(pushState).toHaveBeenCalledTimes(2);
        },
    );

    it('does not copy a pairing token into a second history entry', () => {
        const { win, pushState, fire, location } = fakeWindow('#pair=secret');

        holdBackButton(win);
        fire('pointerup');
        fire('popstate');
        expect(pushState).not.toHaveBeenCalled();

        // Pairing has stripped the fragment: the next touch arms the hold.
        location.hash = '';
        fire('pointerup');
        expect(pushState).toHaveBeenCalledTimes(1);

        fire('pointerup');
        expect(pushState).toHaveBeenCalledTimes(1);
    });

    it('stops holding after the cleanup', () => {
        const { win, pushState, fire } = fakeWindow();

        holdBackButton(win)();
        pushState.mockClear();

        fire('popstate');
        fire('pointerup');
        fire('keyup');

        expect(pushState).not.toHaveBeenCalled();
    });
});
