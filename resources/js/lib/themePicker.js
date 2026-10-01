/**
 * Picks and loads the one theme stylesheet a brand page wears (ADR-0074,
 * D-THM-08). The server renders the first pick as a parser-created link
 * (`ThemeHeadScript::pickedStylesheetUrl()` mirrors `pickThemeStylesheet()`;
 * both read `__fixtures__/themePicks.json`), which blocks the first paint in
 * every browser. Plain JavaScript without imports on purpose: the root
 * template inlines this file verbatim — `export` keywords removed, wrapped
 * in a function — as a classic script right after that link, where it adds
 * the load-error fallback (`Theming\ThemeHeadScript`). The app bundle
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

export const THEME_FAILED_ATTRIBUTE = 'data-theme-failed';

/**
 * The stylesheet URLs that errored on this page, remembered on the root
 * element (space separated) so that no later pick sets a failing href again
 * (one more failed request and an unstyled flash per navigation). A URL
 * stays blocked until a full reload, even when self-heal later recompiles
 * the file under the same hash.
 *
 * @param {any} doc
 * @returns {string[]}
 */
export function failedThemeUrls(doc) {
    const value = doc.documentElement
        ? doc.documentElement.getAttribute(THEME_FAILED_ATTRIBUTE)
        : null;

    return value ? value.split(' ').filter((url) => url !== '') : [];
}

/**
 * @param {any} doc
 * @param {string | null} url
 */
export function rememberFailedTheme(doc, url) {
    if (!url || !doc.documentElement) {
        return;
    }

    const failed = failedThemeUrls(doc);

    if (!failed.includes(url)) {
        failed.push(url);
        doc.documentElement.setAttribute(
            THEME_FAILED_ATTRIBUTE,
            failed.join(' '),
        );
    }
}

/**
 * A pick without the URLs that already failed: a failed choice becomes the
 * default, a failed default becomes nothing (the platform look).
 *
 * @param {ThemePick} pick
 * @param {string[]} failed
 * @returns {ThemePick}
 */
export function skipFailedTheme(pick, failed) {
    if (failed.length === 0) {
        return pick;
    }

    const fallbackUrl =
        pick.fallbackUrl !== null && !failed.includes(pick.fallbackUrl)
            ? pick.fallbackUrl
            : null;
    const url =
        pick.url !== null && !failed.includes(pick.url)
            ? pick.url
            : fallbackUrl;

    return {
        themeId: url === pick.url ? pick.themeId : null,
        url,
        fallbackUrl,
    };
}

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
 * Keeps exactly one theme stylesheet link in the head: the one the server
 * rendered, or a new one when the page started without. A load error moves
 * the link to the default once; a second error — or an error of the default
 * itself — removes it, which leaves the platform look of app.css (Review
 * Focus 1).
 *
 * @param {any} doc
 * @param {ThemePick} requested
 */
export function applyThemeStylesheet(doc, requested) {
    const pick = skipFailedTheme(requested, failedThemeUrls(doc));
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
        doc.head.appendChild(link);
    }

    const element = link;

    element.onerror = function () {
        rememberFailedTheme(doc, element.getAttribute('href'));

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
 * next to it, applied once to the link the server rendered before it.
 *
 * A parser-inserted script waits for the stylesheets above it, so by now
 * that link has loaded (it has a `sheet`) or failed — and its error event
 * fired before any handler existed. A link without a sheet whose href the
 * pick left alone therefore failed: it gets the fallback at once.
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

    const rendered = doc.getElementById(THEME_LINK_ID);
    const renderedHref = rendered ? rendered.getAttribute('href') : null;

    applyThemeStylesheet(doc, pickThemeStylesheet(selection));

    if (
        rendered &&
        doc.getElementById(THEME_LINK_ID) === rendered &&
        rendered.getAttribute('href') === renderedHref &&
        !rendered.sheet &&
        typeof rendered.onerror === 'function'
    ) {
        rendered.onerror();
    }
}
