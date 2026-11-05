/**
 * Keeps a door tablet on the door client when a thumb slips: a drag down at
 * the top of the page must not reload it, and the Back button must not walk
 * out of it onto whatever the browser opened first (a blank page, usually).
 *
 * Neither stops someone who means to leave. A web page cannot hold the Home
 * button; that is the tablet's own screen pinning.
 */

/** Tells the browser a drag past the top of the page is not a reload. */
export function blockPullToRefresh(
    root: Pick<HTMLElement, 'style'> = document.documentElement,
): void {
    root.style.overscrollBehavior = 'none';
}

type DoorWindow = Pick<Window, 'addEventListener' | 'removeEventListener'> & {
    history: Pick<History, 'pushState'>;
    location: Pick<Location, 'hash'>;
};

const GESTURES = ['pointerup', 'keyup'] as const;

/**
 * Keeps one spare history entry on top of the door: Back lands on the entry
 * below it, still this page, and the spare goes straight back on.
 *
 * It goes on at start and once more after the first touch or key, because
 * browsers skip entries nobody interacted with when going back, and an entry
 * pushed before any gesture would be skipped right off the door.
 *
 * A `#pair=` token still in the address bar stays out of the copy: pairing
 * strips the fragment from the current entry only, so a spare pushed now would
 * leave the token behind in the entry below. The first gesture after the strip
 * pushes it instead.
 *
 * Returns the cleanup.
 */
export function holdBackButton(win: DoorWindow = window): () => void {
    function hold(): boolean {
        if (win.location.hash !== '') {
            return false;
        }

        win.history.pushState({ doorBackHold: true }, '');

        return true;
    }

    function onPopState(): void {
        hold();
    }

    function stopWaitingForGesture(): void {
        for (const gesture of GESTURES) {
            win.removeEventListener(gesture, onGesture, { capture: true });
        }
    }

    function onGesture(): void {
        if (hold()) {
            stopWaitingForGesture();
        }
    }

    hold();
    win.addEventListener('popstate', onPopState);

    for (const gesture of GESTURES) {
        win.addEventListener(gesture, onGesture, { capture: true });
    }

    return () => {
        win.removeEventListener('popstate', onPopState);
        stopWaitingForGesture();
    };
}
