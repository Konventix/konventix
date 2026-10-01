/**
 * Theme fonts in the browser (ADR-0074, D-THM-03): the preview's font
 * declarations and the loading of the operator's fonts for it. The page
 * itself never needs this — a theme's stylesheet carries its own
 * `@font-face` rules.
 */
type ThemeFonts = Konventix.Platform.Data.ThemeFontsData;

/** What loading needs of a font file — `ThemeFontData` has it, so has a theme swatch. */
export type LoadableFont = {
    family: string;
    url: string;
    weights: number[];
    styles: string[];
};

/** app.css's `--body-font`; `ThemeStylesheet::DEFAULT_FONT_STACK` on the server. */
export const DEFAULT_FONT_STACK =
    "'Instrument Sans', ui-sans-serif, system-ui, sans-serif, 'Apple Color Emoji', 'Segoe UI Emoji', 'Segoe UI Symbol', 'Noto Color Emoji'";

export function fontWeightDescriptor(weights: number[]): string {
    const usable = weights
        .filter((weight) => weight >= 100 && weight <= 900)
        .sort((a, b) => a - b);

    if (usable.length === 0) {
        return '400';
    }

    const lightest = usable[0];
    const boldest = usable[usable.length - 1];

    return lightest === boldest ? `${lightest}` : `${lightest} ${boldest}`;
}

/**
 * The font declarations for a preview pane. The compiled file only declares
 * a heading font when a theme names one (app.css's `--heading-font:
 * var(--body-font)` covers the rest on the page), but a pane cannot rely on
 * that: the custom property it inherits was resolved against the root's
 * body font. So a pane that changes the body font restates the heading.
 */
export function fontVariables(fonts: ThemeFonts): Record<string, string> {
    const variables: Record<string, string> = {};

    if (fonts.body !== null) {
        variables['--body-font'] = `"${fonts.body}", ${DEFAULT_FONT_STACK}`;
    }

    if (fonts.heading !== null) {
        variables['--heading-font'] = `"${fonts.heading}", var(--body-font)`;
    } else if (fonts.body !== null) {
        variables['--heading-font'] = 'var(--body-font)';
    }

    return variables;
}

const added = new Set<string>();

/**
 * Makes the operator's fonts available to the editor's preview through the
 * FontFace API — same-origin files, so the CSP's `font-src 'self'` covers
 * them. Each file and style once per page; a failed load may be retried.
 */
export function loadThemeFonts(fonts: LoadableFont[]): void {
    if (typeof document === 'undefined' || typeof FontFace === 'undefined') {
        return;
    }

    for (const font of fonts) {
        for (const style of font.styles) {
            const key = `${font.url}|${style}`;

            if (added.has(key)) {
                continue;
            }

            added.add(key);

            const face = new FontFace(
                font.family,
                `url("${font.url}") format("woff2")`,
                {
                    weight: fontWeightDescriptor(font.weights),
                    style,
                    display: 'swap',
                },
            );

            document.fonts.add(face);
            face.load().catch(() => added.delete(key));
        }
    }
}
