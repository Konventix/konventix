/**
 * Whether the hidden scanner input should take focus back after it blurred.
 * `target` is where focus went (null: nowhere), `insideScreen` whether that
 * target lies within the scan screen. Never while an overlay is up, never when
 * focus moved outside the screen, and never away from a real text field or a
 * button (keyboard users tab through the buttons; taps refocus explicitly).
 */
export function shouldRefocusWedge(
    target: { tagName: string } | null,
    insideScreen: boolean,
    overlayOpen: boolean,
): boolean {
    if (overlayOpen) {
        return false;
    }

    if (target === null) {
        return true;
    }

    if (!insideScreen) {
        return false;
    }

    return !['INPUT', 'TEXTAREA', 'SELECT', 'BUTTON'].includes(
        target.tagName.toUpperCase(),
    );
}
