/**
 * Picks and loads the one theme stylesheet a brand page wears (ADR-0074,
 * D-THM-08). Plain JavaScript without imports on purpose: the root
 * template inlines this file verbatim — `export` keywords removed, wrapped
 * in a function — as a classic script in the page head, so the stylesheet
 * is chosen before first paint (`Theming\ThemeHeadScript`). The app bundle
 * imports the same functions to follow a changed choice without a reload
 * (`brandTheme.ts`). Keep it free of imports, of syntax a browser of the
 * last two years cannot parse, and of the character sequence that closes a
 * script element.
 *
 * @typedef {{ id: string, url: string | null }} ThemeOptionLike
 * @typedef {{ themeId: string, generation: number }} ThemeChoiceLike
 * @typedef {{ defaultThemeId: string | null, generation: number, options: ThemeOptionLike[], choice: ThemeChoiceLike | null }} ThemeSelectionLike
 * @typedef {{ themeId: string | null, url: string | null, fallbackUrl: string | null }} ThemePick
 */

export const THEME_LINK_ID = 'konventix-theme';

export const THEME_SELECTION_ID = 'konventix-theme-selection';

/**
 * The stored choice when the brand still offers it with a file and it was
 * made in the current generation (a reset increments it, D-THM-06), the
 * brand default otherwise. The default is also the fallback for a load
 * error.
 *
 * @param {ThemeSelectionLike} selection
 * @returns {ThemePick}
 */
export function pickThemeStylesheet(selection) {
    /** @type {Map<string, string>} */
    const urls = new Map();
    const options =
        selection && Array.isArray(selection.options) ? selection.options : [];

    for (const option of options) {
        if (
            option &&
            typeof option.id === 'string' &&
            typeof option.url === 'string' &&
            option.url !== ''
        ) {
            urls.set(option.id, option.url);
        }
    }

    const defaultId =
        selection && typeof selection.defaultThemeId === 'string'
            ? selection.defaultThemeId
            : null;
    const fallbackUrl =
        defaultId !== null ? (urls.get(defaultId) ?? null) : null;
    const choice = selection ? selection.choice : null;

    if (
        choice &&
        typeof choice.themeId === 'string' &&
        choice.generation === selection.generation &&
        urls.has(choice.themeId)
    ) {
        return {
            themeId: choice.themeId,
            url: urls.get(choice.themeId) ?? null,
            fallbackUrl,
        };
    }

    return {
        themeId: fallbackUrl === null ? null : defaultId,
        url: fallbackUrl,
        fallbackUrl,
    };
}

/**
 * Keeps exactly one theme stylesheet link in the head. `blocking="render"`
 * makes the script-inserted link block the first paint like a parser
 * inserted one. A load error moves the link to the default once; a second
 * error — or an error of the default itself — removes it, which leaves the
 * platform look of app.css (Review Focus 1).
 *
 * @param {any} doc
 * @param {ThemePick} pick
 */
export function applyThemeStylesheet(doc, pick) {
    let link = doc.getElementById(THEME_LINK_ID);

    if (pick.url === null) {
        if (link) {
            link.remove();
        }

        return;
    }

    if (!link) {
        link = doc.createElement('link');
        link.id = THEME_LINK_ID;
        link.rel = 'stylesheet';
        link.setAttribute('blocking', 'render');
        doc.head.appendChild(link);
    }

    const element = link;

    element.onerror = function () {
        if (
            pick.fallbackUrl !== null &&
            element.getAttribute('href') !== pick.fallbackUrl
        ) {
            element.setAttribute('href', pick.fallbackUrl);

            return;
        }

        element.remove();
    };

    if (element.getAttribute('href') !== pick.url) {
        element.setAttribute('href', pick.url);
    }
}

/**
 * The head script's entry point: the selection JSON the server rendered
 * next to it, applied once.
 *
 * @param {any} doc
 */
export function bootThemeFromHead(doc) {
    const source = doc.getElementById(THEME_SELECTION_ID);

    if (!source) {
        return;
    }

    let selection = null;

    try {
        selection = JSON.parse(source.textContent || 'null');
    } catch {
        return;
    }

    if (!selection) {
        return;
    }

    applyThemeStylesheet(doc, pickThemeStylesheet(selection));
}
