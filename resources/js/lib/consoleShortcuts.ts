/**
 * The key handling behind the console's keyboard shortcuts (#677, ADR-0099
 * point 9, D-SRC-12). Plain DOM and no Vue, so the rules are testable by
 * feeding it `KeyboardEvent`s.
 *
 * The keys are the ones GitHub and GitLab use, so people recognise them:
 * `?` shows the list, `/` and `s` go to the search field, `g` then a letter
 * goes to an area, `Ctrl/Cmd+K` opens the palette. A shortcut only opens
 * something, it never changes a state.
 *
 * Rules, each of them tested:
 *  - Plain keys are silent in a field (input, textarea, select, contenteditable
 *    and the ARIA text roles), in a menu or a list box (which have type-ahead of
 *    their own), in any open dialog or sheet, with Ctrl, Alt or Meta held, while
 *    an input method composes text, and on pages that own their plain keys (the
 *    seat plan editor) and say so with `suppressConsoleShortcuts()`.
 *  - They read `event.key`, never `event.code`, so a German or French keyboard
 *    gets what is printed on the key. `?` and `/` are shifted on a German
 *    layout, so Shift is allowed on them; on a layout where they sit behind
 *    AltGr, the AltGr press is not read as Ctrl+Alt.
 *  - `Ctrl/Cmd+K` is not a plain key and is not governed by the switch: WCAG
 *    2.1.4 asks that single-character shortcuts can be turned off, and this
 *    one has a modifier. On a Mac only `Cmd+K` counts, because `Ctrl+K` there
 *    deletes to the end of the line in text fields.
 *  - `Esc` takes focus off the main content. A visit puts it there for screen
 *    readers (`focusOnNavigate`), and after a keyboard shortcut the browser
 *    draws its ring around the whole page. Not a plain key either, so the
 *    switch does not govern it. It leaves every other element alone: a dialog
 *    or a menu has its own `Esc`, and someone tabbing keeps their place.
 */

/** How long `g` waits for its second key; GitLab's sequences wait one second too. */
export const SEQUENCE_TIMEOUT_MS = 1000;

export type ShortcutTarget = {
    /** One lowercase letter, declared by the owning module on its navigation item. */
    shortcut: string | null;
    url: string;
    label: string;
    external: boolean;
};

export type ShortcutOptions = {
    /** Whether the account wants plain keys (D-SRC-13). `Ctrl/Cmd+K` ignores it. */
    plainKeys: () => boolean;
    /** True while a page that owns its plain keys is open. */
    suppressed: () => boolean;
    isMac: boolean;
    /** The entries the person can see, with the letters their modules gave them. */
    targets: () => ShortcutTarget[];
    openPalette: () => void;
    openHelp: () => void;
    focusSearch: () => void;
    visit: (target: ShortcutTarget) => void;
    /** For tests; the real document otherwise. */
    document?: Document;
};

const MODIFIER_KEYS = new Set([
    'Shift',
    'Control',
    'Alt',
    'AltGraph',
    'Meta',
    'CapsLock',
    'OS',
]);

const TYPING_TAGS = new Set(['INPUT', 'TEXTAREA', 'SELECT']);

/** Roles whose widgets read letters themselves (type-ahead) or take text. */
const OWN_KEY_ROLES =
    '[role="textbox"],[role="searchbox"],[role="combobox"],[role="spinbutton"],[role="listbox"],[role="menu"],[role="menubar"]';

const OPEN_DIALOG = '[role="dialog"],[role="alertdialog"],dialog[open]';

/** Where a visit puts the focus (`focusOnNavigate`). */
const MAIN_CONTENT_ID = 'main-content';

export function isMacPlatform(
    nav:
        | Pick<Navigator, 'platform' | 'userAgent'>
        | undefined = typeof navigator === 'undefined' ? undefined : navigator,
): boolean {
    return /Mac|iPhone|iPad|iPod/i.test(nav?.platform || nav?.userAgent || '');
}

/** A field, or something inside a widget that takes the letters itself. */
export function isTypingTarget(target: EventTarget | null): boolean {
    if (target === null || typeof (target as Element).closest !== 'function') {
        return false;
    }

    const element = target as HTMLElement;

    if (
        TYPING_TAGS.has(element.tagName) ||
        element.isContentEditable === true
    ) {
        return true;
    }

    return (
        element.closest(
            `[contenteditable]:not([contenteditable="false"]),${OWN_KEY_ROLES}`,
        ) !== null
    );
}

export function hasOpenDialog(doc: Document): boolean {
    return doc.querySelector(OPEN_DIALOG) !== null;
}

/**
 * Ctrl, Alt or Meta held, as a shortcut sees it. AltGr counts as no modifier:
 * Windows reports it as Ctrl+Alt, and it is how people type `/` or `?` on some
 * layouts.
 */
function modified(event: KeyboardEvent): boolean {
    const altGraph = event.getModifierState?.('AltGraph') === true;

    return event.metaKey || (!altGraph && (event.ctrlKey || event.altKey));
}

export function createConsoleShortcuts(options: ShortcutOptions) {
    const doc =
        options.document ?? (typeof document === 'undefined' ? null : document);
    let pending = false;
    let timer: ReturnType<typeof setTimeout> | null = null;

    function reset(): void {
        pending = false;

        if (timer !== null) {
            clearTimeout(timer);
            timer = null;
        }
    }

    function arm(): void {
        reset();
        pending = true;
        timer = setTimeout(reset, SEQUENCE_TIMEOUT_MS);
    }

    function isPaletteKey(event: KeyboardEvent): boolean {
        if (event.key.toLowerCase() !== 'k' || event.shiftKey || event.altKey) {
            return false;
        }

        return options.isMac
            ? event.metaKey && !event.ctrlKey
            : event.ctrlKey && !event.metaKey;
    }

    function handle(event: KeyboardEvent): void {
        if (event.defaultPrevented) {
            return;
        }

        // An input method (Japanese, Chinese, dead keys) is still composing:
        // the keys belong to it. 229 is what browsers report during composition.
        if (event.isComposing || event.keyCode === 229) {
            reset();

            return;
        }

        if (typeof event.key !== 'string' || MODIFIER_KEYS.has(event.key)) {
            return;
        }

        if (isPaletteKey(event)) {
            reset();
            // Swallowed even when nothing opens, so the browser's own
            // Ctrl/Cmd+K (its search bar) never half-fires beside the page's.
            event.preventDefault();

            // Over another dialog it would stack on top of a question the
            // person has not answered; with the palette open it is a no-op.
            if (doc === null || !hasOpenDialog(doc)) {
                options.openPalette();
            }

            return;
        }

        if (event.key === 'Escape') {
            reset();

            if (
                !options.suppressed() &&
                !modified(event) &&
                doc?.activeElement?.id === MAIN_CONTENT_ID &&
                !hasOpenDialog(doc)
            ) {
                (doc.activeElement as HTMLElement).blur();
            }

            return;
        }

        if (
            !options.plainKeys() ||
            options.suppressed() ||
            modified(event) ||
            isTypingTarget(event.target) ||
            (doc !== null && hasOpenDialog(doc))
        ) {
            reset();

            return;
        }

        // Holding a key down is not pressing it again.
        if (event.repeat) {
            return;
        }

        if (pending) {
            reset();
            const letter = event.shiftKey ? null : event.key.toLowerCase();
            const target =
                letter === null
                    ? undefined
                    : options
                          .targets()
                          .find((candidate) => candidate.shortcut === letter);

            if (target !== undefined) {
                event.preventDefault();
                options.visit(target);
            }

            return;
        }

        // `?` and `/` are Shift+key on a German layout; letters are lowercase
        // keys, so a capital (Shift or Caps Lock) is somebody typing, not a shortcut.
        switch (event.key) {
            case '?':
                event.preventDefault();
                options.openHelp();

                return;
            case '/':
            case 's':
                event.preventDefault();
                options.focusSearch();

                return;
            case 'g':
                if (!event.shiftKey) {
                    arm();
                }

                return;
            default:
        }
    }

    return { handle, reset };
}
