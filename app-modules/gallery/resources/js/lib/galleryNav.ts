/**
 * Keyboard and swipe for the expanded panel (spec §6): ←/→ and A/D step,
 * Esc closes, and nothing fires while focus is in a text field — the panel
 * holds the comment composer.
 */
export type NavAction = 'previous' | 'next' | 'close';

const TYPING = new Set(['INPUT', 'TEXTAREA', 'SELECT']);

export function actionForKey(
    key: string,
    target?: { tagName?: string; isContentEditable?: boolean } | null,
): NavAction | null {
    if (
        target &&
        (TYPING.has((target.tagName ?? '').toUpperCase()) ||
            target.isContentEditable)
    ) {
        return null;
    }

    switch (key) {
        case 'ArrowLeft':
        case 'a':
        case 'A':
            return 'previous';
        case 'ArrowRight':
        case 'd':
        case 'D':
            return 'next';
        case 'Escape':
            return 'close';
        default:
            return null;
    }
}

export function neighbourIndex(
    index: number,
    total: number,
    action: 'previous' | 'next',
): number | null {
    const next = action === 'next' ? index + 1 : index - 1;

    return next < 0 || next >= total ? null : next;
}

export function swipeAction(
    dx: number,
    dy: number,
    threshold = 50,
): 'previous' | 'next' | null {
    if (Math.abs(dx) < threshold || Math.abs(dy) > Math.abs(dx)) {
        return null;
    }

    return dx < 0 ? 'next' : 'previous';
}

/**
 * Whether a keydown belongs to the browser or to something else on the
 * page rather than to the gallery: Alt/Ctrl/Meta chords (Alt+← is Back),
 * Shift+arrows, and anything inside another dialog (the report dialog owns
 * Esc and the arrows while it is open). The panel itself may be a dialog
 * on small screens and is marked `data-gallery-panel`.
 */
export function keyBelongsElsewhere(
    event: {
        key: string;
        altKey?: boolean;
        ctrlKey?: boolean;
        metaKey?: boolean;
        shiftKey?: boolean;
        defaultPrevented?: boolean;
    },
    target?: { closest?: (selector: string) => unknown } | null,
): boolean {
    if (
        event.defaultPrevented ||
        event.altKey ||
        event.ctrlKey ||
        event.metaKey ||
        (event.shiftKey && event.key.startsWith('Arrow'))
    ) {
        return true;
    }

    return Boolean(
        target?.closest?.('[role="dialog"]:not([data-gallery-panel])'),
    );
}
