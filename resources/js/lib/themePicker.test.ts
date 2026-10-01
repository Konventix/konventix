import { describe, expect, it } from 'vitest';
import themePicks from './__fixtures__/themePicks.json';
import {
    applyThemeStylesheet,
    bootThemeFromHead,
    failedThemeUrls,
    rememberFailedTheme,
    skipFailedTheme,
    pickThemeStylesheet,
    THEME_LINK_ID,
    THEME_SELECTION_ID,
} from './themePicker.js';
import pickerSource from './themePicker.js?raw';

/**
 * D-THM-08: the server renders the picked stylesheet link (final review I2)
 * and the head script falls back to the brand default on a load error
 * (Review Focus 1, 2), then follows later changes.
 * Node only — the DOM wrapper runs against the small fake below, which
 * implements exactly the calls the wrapper makes.
 */
type FakeLink = {
    id: string;
    rel: string;
    attributes: Record<string, string>;
    removed: boolean;
    sheet?: object | null;
    onerror: null | (() => void);
    setAttribute(name: string, value: string): void;
    getAttribute(name: string): string | null;
    remove(): void;
};

function fakeLink(): FakeLink {
    return {
        id: '',
        rel: '',
        attributes: {},
        removed: false,
        onerror: null,
        setAttribute(name: string, value: string) {
            this.attributes[name] = value;
        },
        getAttribute(name: string) {
            return this.attributes[name] ?? null;
        },
        remove() {
            this.removed = true;
        },
    };
}

/**
 * The link the server rendered: parser-created, so a script after it runs
 * only once the file has loaded (it has a sheet) or failed (it has none).
 */
function serverLink(href: string, loaded: boolean): FakeLink {
    const link = fakeLink();

    link.id = THEME_LINK_ID;
    link.rel = 'stylesheet';
    link.setAttribute('href', href);
    link.sheet = loaded ? {} : null;

    return link;
}

function fakeDocument(selectionJson?: string, rendered?: FakeLink) {
    const appended: FakeLink[] = rendered ? [rendered] : [];

    const root: Record<string, string> = {};
    const doc = {
        documentElement: {
            getAttribute: (name: string): string | null => root[name] ?? null,
            setAttribute: (name: string, value: string): void => {
                root[name] = value;
            },
        },
        head: {
            appendChild(element: FakeLink): FakeLink {
                appended.push(element);

                return element;
            },
        },
        getElementById(id: string): FakeLink | { textContent: string } | null {
            if (id === THEME_SELECTION_ID) {
                return selectionJson === undefined
                    ? null
                    : { textContent: selectionJson };
            }

            return (
                appended.find(
                    (element) => element.id === id && !element.removed,
                ) ?? null
            );
        },
        createElement(): FakeLink {
            return fakeLink();
        },
    };

    const live = (): FakeLink[] =>
        appended.filter((element) => !element.removed);

    return { doc, live };
}

const brandTheme = {
    id: 'theme-brand',
    url: '/theme-assets/css/theme-brand/aaaaaaaaaaaaaaaa.css',
};
const retro = {
    id: 'theme-retro',
    url: '/theme-assets/css/theme-retro/bbbbbbbbbbbbbbbb.css',
};

function selection(overrides: Record<string, unknown> = {}) {
    return {
        brandId: 'brand',
        defaultThemeId: 'theme-brand',
        generation: 2,
        options: [brandTheme, retro],
        choice: null,
        ...overrides,
    };
}

describe('pickThemeStylesheet', () => {
    // The same cases pin ThemeHeadScript::pickedStylesheetUrl() in PHP
    // (ThemeHeadScriptTest), so the server's link and this pick agree.
    it.each(themePicks)('$case', ({ selection: cases, url }) => {
        expect(pickThemeStylesheet(cases).url).toBe(url);
    });

    it('picks the default when there is no stored choice', () => {
        expect(pickThemeStylesheet(selection())).toEqual({
            themeId: 'theme-brand',
            url: brandTheme.url,
            fallbackUrl: brandTheme.url,
        });
    });

    it('picks a stored choice that is offered and from this generation', () => {
        expect(
            pickThemeStylesheet(
                selection({
                    choice: { themeId: 'theme-retro', generation: 2 },
                }),
            ),
        ).toEqual({
            themeId: 'theme-retro',
            url: retro.url,
            fallbackUrl: brandTheme.url,
        });
    });

    it('falls back to the default for a choice the brand no longer offers', () => {
        expect(
            pickThemeStylesheet(
                selection({ choice: { themeId: 'theme-gone', generation: 2 } }),
            ).themeId,
        ).toBe('theme-brand');
    });

    it('falls back to the default for a choice made before the last reset', () => {
        expect(
            pickThemeStylesheet(
                selection({
                    choice: { themeId: 'theme-retro', generation: 1 },
                }),
            ).themeId,
        ).toBe('theme-brand');
    });

    it('skips an option without a file and picks nothing when the default has none', () => {
        const noFiles = selection({
            options: [{ id: 'theme-brand', url: null }, retro],
            choice: null,
        });

        expect(pickThemeStylesheet(noFiles)).toEqual({
            themeId: null,
            url: null,
            fallbackUrl: null,
        });
    });

    it('picks nothing for a selection without options', () => {
        expect(pickThemeStylesheet(selection({ options: [] }))).toEqual({
            themeId: null,
            url: null,
            fallbackUrl: null,
        });
    });
});

describe('applyThemeStylesheet', () => {
    it('inserts exactly one stylesheet link and moves it on the next pick', () => {
        const { doc, live } = fakeDocument();

        applyThemeStylesheet(doc, pickThemeStylesheet(selection()));
        applyThemeStylesheet(
            doc,
            pickThemeStylesheet(
                selection({
                    choice: { themeId: 'theme-retro', generation: 2 },
                }),
            ),
        );

        expect(live()).toHaveLength(1);
        expect(live()[0].id).toBe(THEME_LINK_ID);
        expect(live()[0].rel).toBe('stylesheet');
        expect(live()[0].getAttribute('href')).toBe(retro.url);
    });

    it('falls back to the default on a load error, then to the platform look', () => {
        const { doc, live } = fakeDocument();

        applyThemeStylesheet(
            doc,
            pickThemeStylesheet(
                selection({
                    choice: { themeId: 'theme-retro', generation: 2 },
                }),
            ),
        );
        live()[0].onerror?.();

        expect(live()[0].getAttribute('href')).toBe(brandTheme.url);

        live()[0].onerror?.();

        expect(live()).toHaveLength(0);
    });

    it('removes the link at once when the default itself fails', () => {
        const { doc, live } = fakeDocument();

        applyThemeStylesheet(doc, pickThemeStylesheet(selection()));
        live()[0].onerror?.();

        expect(live()).toHaveLength(0);
    });

    it('removes the link for an empty pick', () => {
        const { doc, live } = fakeDocument();

        applyThemeStylesheet(doc, pickThemeStylesheet(selection()));
        applyThemeStylesheet(doc, {
            themeId: null,
            url: null,
            fallbackUrl: null,
        });

        expect(live()).toHaveLength(0);
    });
});

describe('a URL that failed stays failed', () => {
    it('is not set again by a later pick after the default failed', () => {
        const { doc, live } = fakeDocument();

        applyThemeStylesheet(doc, pickThemeStylesheet(selection()));
        live()[0].onerror?.();
        applyThemeStylesheet(doc, pickThemeStylesheet(selection()));

        expect(live()).toHaveLength(0);
    });

    it('is replaced by the default on a later pick after a chosen file failed', () => {
        const { doc, live } = fakeDocument();
        const chosen = selection({
            choice: { themeId: 'theme-retro', generation: 2 },
        });

        applyThemeStylesheet(doc, pickThemeStylesheet(chosen));
        live()[0].onerror?.();
        applyThemeStylesheet(doc, pickThemeStylesheet(chosen));

        expect(live()).toHaveLength(1);
        expect(live()[0].getAttribute('href')).toBe(brandTheme.url);
    });

    it('lists the failed URLs and filters a pick', () => {
        const { doc } = fakeDocument();

        rememberFailedTheme(doc, retro.url);

        expect(failedThemeUrls(doc)).toEqual([retro.url]);
        expect(
            skipFailedTheme(
                {
                    themeId: 'theme-retro',
                    url: retro.url,
                    fallbackUrl: brandTheme.url,
                },
                failedThemeUrls(doc),
            ),
        ).toEqual({
            themeId: null,
            url: brandTheme.url,
            fallbackUrl: brandTheme.url,
        });
        expect(
            skipFailedTheme(
                { themeId: null, url: null, fallbackUrl: null },
                [],
            ),
        ).toEqual({ themeId: null, url: null, fallbackUrl: null });
    });
});

describe('bootThemeFromHead', () => {
    it('keeps the link the server rendered and watches it for a load error', () => {
        const rendered = serverLink(brandTheme.url, true);
        const { doc, live } = fakeDocument(
            JSON.stringify(selection()),
            rendered,
        );

        bootThemeFromHead(doc);

        expect(live()).toEqual([rendered]);
        expect(rendered.getAttribute('href')).toBe(brandTheme.url);

        rendered.onerror?.();

        expect(live()).toHaveLength(0);
    });

    it('falls back at once when the chosen file failed before the script ran', () => {
        const chosen = selection({
            choice: { themeId: 'theme-retro', generation: 2 },
        });
        const rendered = serverLink(retro.url, false);
        const { doc, live } = fakeDocument(JSON.stringify(chosen), rendered);

        bootThemeFromHead(doc);

        expect(live()).toEqual([rendered]);
        expect(rendered.getAttribute('href')).toBe(brandTheme.url);
        expect(failedThemeUrls(doc)).toEqual([retro.url]);
    });

    it('removes the link when the default failed before the script ran', () => {
        const { doc, live } = fakeDocument(
            JSON.stringify(selection()),
            serverLink(brandTheme.url, false),
        );

        bootThemeFromHead(doc);

        expect(live()).toHaveLength(0);
    });

    it('inserts the picked link when the page carries none', () => {
        const { doc, live } = fakeDocument(JSON.stringify(selection()));

        bootThemeFromHead(doc);

        expect(live()[0].getAttribute('href')).toBe(brandTheme.url);
    });

    it('does nothing without a selection or with JSON it cannot read', () => {
        const missing = fakeDocument();
        const broken = fakeDocument('{not json');

        bootThemeFromHead(missing.doc);
        bootThemeFromHead(broken.doc);

        expect(missing.live()).toHaveLength(0);
        expect(broken.live()).toHaveLength(0);
    });
});

describe('the head copy', () => {
    it('imports nothing and cannot close the script element it is inlined into', () => {
        expect(pickerSource).not.toMatch(/^\s*import\s/m);
        expect(pickerSource.toLowerCase()).not.toContain('</script');
        expect(pickerSource).not.toContain('<!--');
    });
});
