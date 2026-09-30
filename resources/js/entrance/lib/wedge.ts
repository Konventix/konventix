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

/**
 * Keystrokes that reach an open verdict overlay. A hardware scanner types the
 * code and presses Enter; with a button focused that Enter would click it,
 * answering an ADR-0066 document check nobody looked at or dismissing a red
 * refusal. So the overlay listens with this buffer instead.
 *
 * A scanner is told apart from an operator by rhythm and length: a scanner
 * sends its characters within a few milliseconds of each other and a code is
 * long, while a person's keys (Tab, Space, Enter on a focused button) are
 * spaced by hundreds of milliseconds and never add up to `minLength`
 * characters inside `gapMs` steps. Only an Enter that ends such a burst is a
 * code (`consumed`: the caller must `preventDefault()` it); every other Enter
 * is left to the focused button.
 */
export function createOverlayKeyBuffer(
    options: { gapMs?: number; minLength?: number } = {},
) {
    const gapMs = options.gapMs ?? 100;
    const minLength = options.minLength ?? 6;
    let chars = '';
    let lastAt = 0;

    return {
        push(
            key: string,
            at: number,
        ): { consumed: boolean; code: string | null } {
            if (chars !== '' && at - lastAt > gapMs) {
                chars = '';
            }

            if (key === 'Enter') {
                const code = chars;

                chars = '';

                if (code.length >= minLength) {
                    return { consumed: true, code };
                }

                return { consumed: false, code: null };
            }

            // Printable characters only: Tab, Shift, arrows and friends have
            // a name longer than one character.
            if (key.length === 1) {
                chars += key;
                lastAt = at;
            }

            return { consumed: false, code: null };
        },
        reset(): void {
            chars = '';
        },
    };
}

/**
 * For a sheet with text fields that stays up while a hardware scanner can
 * still be read (the name tag sheet): the scanner types its code into the
 * focused field before its Enter arrives. `push` is given the fields' value
 * at each keydown; when the Enter that ends a scanner burst comes, it says the
 * key is `consumed` and returns the fields as they were before the burst's
 * first key (`restore`), so no scanned character stays behind.
 */
export function createFieldBurstGuard<T>(
    options: { gapMs?: number; minLength?: number } = {},
) {
    const gapMs = options.gapMs ?? 100;
    const keys = createOverlayKeyBuffer(options);
    let lastAt = 0;
    let before: T | null = null;

    return {
        push(
            key: string,
            at: number,
            fields: T,
        ): { consumed: boolean; restore: T | null } {
            if (key.length === 1) {
                if (at - lastAt > gapMs) {
                    before = fields;
                }

                lastAt = at;
            }

            const { consumed } = keys.push(key, at);

            return { consumed, restore: consumed ? before : null };
        },
    };
}
