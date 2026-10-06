/**
 * The status emoji's client rules (#110). The server is the authority
 * (`ProfileUpdateData`: one grapheme, not a lone ASCII character); this keeps
 * the picker from offering back a value it would refuse.
 */
export type EmojiSelection = { i?: string };

/** What the picker puts in the form. */
export function isSingleEmoji(value: string): boolean {
    if (value === '' || /^[\x00-\x7F]$/.test(value)) {
        return false;
    }

    const segments = new Intl.Segmenter(undefined, { granularity: 'grapheme' });

    return [...segments.segment(value)].length === 1;
}

export function emojiFromSelection(
    selection: EmojiSelection | null | undefined,
): string | null {
    const value = selection?.i;

    return typeof value === 'string' && isSingleEmoji(value) ? value : null;
}

/**
 * The picker's own `auto` theme follows the operating system; the site's
 * appearance is the `dark` class on the document root (`useAppearance`).
 */
export function pickerTheme(root: {
    classList: { contains(name: string): boolean };
}): 'light' | 'dark' {
    return root.classList.contains('dark') ? 'dark' : 'light';
}
