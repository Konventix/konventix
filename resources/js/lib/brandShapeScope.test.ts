import { describe, expect, it } from 'vitest';
import {
    brandShapeGuardIgnores,
    consoleOnlySources,
} from '../../../contrib/eslint/brand-shape-scope.js';
import {
    BRAND_SHAPE_OPTIONS,
    findRawShapeUtilities,
    findUnthemedFilledControls,
} from '../../../contrib/eslint/konventix-plugin.js';

/**
 * Plan slice 5b, "Resolved" 21: the brand shape guard reads every Vue file
 * a brand page can draw and skips the console. Outside the console's own
 * admin/ folders "console only" is a claim, and this proves it against the
 * import graph: from every non-admin page, the brand layouts and every
 * component a module registers for a brand slot, hub card or block view,
 * nothing on the console-only list — and nothing in an admin/ folder — is
 * reachable.
 *
 * Read through `import.meta.glob`, like moduleImports.test.ts. The graph
 * follows static imports, `import()` and literal
 * `resolveRegisteredComponent('…')` names; a name built at runtime is not
 * followed, which could only make a console-only entry look safe, so the
 * list holds files the console's pages import, never a shared one.
 */
const sources = import.meta.glob<string>(
    [
        '/resources/js/**/*.{vue,ts}',
        '/app-modules/*/resources/js/**/*.{vue,ts}',
        '!**/*.test.ts',
        '!/resources/js/{actions,routes,wayfinder}/**',
    ],
    { query: '?raw', import: 'default', eager: true },
);

const PREVIEW = '/resources/js/components/admin/theme/ThemePreview.vue';

/** A console file the brand guard skips, pinned here because it previews brand pages. */
const previewSources = import.meta.glob<string>(
    '/resources/js/components/admin/theme/ThemePreview.vue',
    { query: '?raw', import: 'default', eager: true },
);

const registrations = import.meta.glob<string>(
    [
        '/app-modules/*/src/Providers/*.php',
        '/app-modules/*/src/Blocks/**/*.php',
    ],
    { query: '?raw', import: 'default', eager: true },
);

/** Slots the console renders; every other slot, every hub card and every block view is a brand page's. */
const CONSOLE_SLOT =
    /^(?:admin\.|event\.admin\.|registration\.type-editor\.|registration\.quota-form\.|competition\.admin\.)/;

const BRAND_LAYOUTS = [
    '/resources/js/layouts/AppTopbarLayout.vue',
    '/resources/js/layouts/AuthLayout.vue',
    '/resources/js/layouts/settings/Layout.vue',
];

/** The four reviewed exemption regions (plan "Resolved" 25), one each. */
const EXEMPTIONS = {
    '/app-modules/community/resources/js/pages/community/Profile.vue': 1,
    '/app-modules/staffing/resources/js/components/CrewSection.vue': 1,
    '/resources/js/components/EnvironmentRibbon.vue': 1,
    '/resources/js/components/ThemeChoiceSelector.vue': 1,
};

/** Node-free `join()`: enough for the `.`/`..` segments an import can carry. */
function resolveRelative(from: string, specifier: string): string {
    const segments = from.split('/').slice(0, -1);

    for (const segment of specifier.split('/')) {
        if (segment === '.' || segment === '') {
            continue;
        }

        if (segment === '..') {
            segments.pop();

            continue;
        }

        segments.push(segment);
    }

    return segments.join('/');
}

function resolveImport(from: string, specifier: string): string | null {
    let base: string;

    if (specifier.startsWith('@/')) {
        base = `/resources/js/${specifier.slice(2)}`;
    } else if (specifier.startsWith('.')) {
        base = resolveRelative(from, specifier);
    } else {
        return null;
    }

    return (
        [base, `${base}.vue`, `${base}.ts`, `${base}/index.ts`].find(
            (candidate) => candidate in sources,
        ) ?? null
    );
}

/** `<module>/<path>` is the module's component, anything else a host one (lib/moduleComponents.ts). */
function registeredComponent(name: string): string | null {
    const match = /^([a-z-]+)\/(.+)$/.exec(name);
    const candidates = [
        match === null
            ? ''
            : `/app-modules/${match[1]}/resources/js/components/${match[2]}.vue`,
        `/resources/js/components/${name}.vue`,
    ];

    return candidates.find((candidate) => candidate in sources) ?? null;
}

function brandRegisteredNames(): string[] {
    const names: string[] = [];

    for (const php of Object.values(registrations)) {
        for (const match of php.matchAll(
            /\b(slot|key):\s*'([^']+)',[\s\S]{0,400}?\bcomponent:\s*'([^']+)'/g,
        )) {
            if (match[1] === 'key' || !CONSOLE_SLOT.test(match[2])) {
                names.push(match[3]);
            }
        }

        for (const match of php.matchAll(
            /'([a-z-]+\/blocks\/(?!editors\/)[A-Za-z/]+)'/g,
        )) {
            names.push(match[1]);
        }
    }

    return names;
}

function brandReachable(): Set<string> {
    const pending = [
        ...Object.keys(sources).filter((path) =>
            /\/resources\/js\/pages\/(?!admin\/).+\.vue$/.test(path),
        ),
        ...BRAND_LAYOUTS,
        ...brandRegisteredNames()
            .map(registeredComponent)
            .filter((path): path is string => path !== null),
    ];
    const reached = new Set<string>();

    while (pending.length > 0) {
        const path = pending.pop() as string;

        if (reached.has(path) || !(path in sources)) {
            continue;
        }

        reached.add(path);

        for (const match of sources[path].matchAll(
            /(?:from|import)\s*\(?\s*'([^']+)'/g,
        )) {
            const target = resolveImport(path, match[1]);

            if (target !== null) {
                pending.push(target);
            }
        }

        for (const match of sources[path].matchAll(
            /resolveRegisteredComponent\(\s*'([^']+)'/g,
        )) {
            const target = registeredComponent(match[1]);

            if (target !== null) {
                pending.push(target);
            }
        }
    }

    return reached;
}

function isConsoleOnly(path: string): boolean {
    return consoleOnlySources.some((source) =>
        source.endsWith('/')
            ? path.startsWith(`/${source}`)
            : path === `/${source}`,
    );
}

function isConsolePath(path: string): boolean {
    return (
        /\/(?:pages|components)\/admin\//.test(path) ||
        path === '/resources/js/layouts/AdminLayout.vue'
    );
}

/** The same files ESLint's brand block reads (`brandShapeGuardIgnores`). */
function isGuarded(path: string): boolean {
    return (
        path.endsWith('.vue') &&
        !path.startsWith('/resources/js/components/ui/') &&
        !path.startsWith('/resources/js/entrance/') &&
        !isConsolePath(path) &&
        !isConsoleOnly(path)
    );
}

describe('the brand shape guard', () => {
    const reached = brandReachable();

    it('finds the brand pages through pages, layouts, slots, hub cards and blocks', () => {
        expect([...reached]).toEqual(
            expect.arrayContaining([
                '/resources/js/components/AppTopbar.vue',
                '/app-modules/registration/resources/js/components/EventOffers.vue',
                '/app-modules/competition/resources/js/components/hub/NextGamesCard.vue',
                '/app-modules/platform/resources/js/components/blocks/HeroBlock.vue',
            ]),
        );
        expect(
            reached.has(
                '/app-modules/platform/resources/js/components/blocks/editors/HeroEditor.vue',
            ),
        ).toBe(false);
    });

    it('skips nothing a brand page draws', () => {
        expect(
            [...reached].filter(
                (path) => isConsoleOnly(path) || isConsolePath(path),
            ),
        ).toEqual([]);
    });

    it('lists only console-only sources that exist', () => {
        for (const source of consoleOnlySources) {
            expect(
                Object.keys(sources).some((path) =>
                    source.endsWith('/')
                        ? path.startsWith(`/${source}`)
                        : path === `/${source}`,
                ),
                source,
            ).toBe(true);
        }
    });

    it('ignores in ESLint exactly what this test skips', () => {
        expect(brandShapeGuardIgnores).toEqual([
            'resources/js/components/ui/**',
            'resources/js/entrance/**',
            'resources/js/layouts/AdminLayout.vue',
            '**/pages/admin/**',
            '**/components/admin/**',
            ...consoleOnlySources.map((source) =>
                source.endsWith('/') ? `${source}**` : source,
            ),
        ]);
    });

    it('keeps every brand-facing Vue file on group tokens', () => {
        const guarded = Object.entries(sources).filter(([path]) =>
            isGuarded(path),
        );

        expect(guarded.length).toBeGreaterThan(150);

        for (const [path, source] of guarded) {
            expect(
                findRawShapeUtilities(source, BRAND_SHAPE_OPTIONS),
                path,
            ).toEqual([]);
        }
    });

    it('gives every filled control of a brand file the flat edge and shadow', () => {
        for (const [path, source] of Object.entries(sources)) {
            if (isGuarded(path)) {
                expect(findUnthemedFilledControls(source), path).toEqual([]);
            }
        }
    });

    it('keeps the theme editor preview samples on group tokens, though the console is not guarded', () => {
        const preview = previewSources[PREVIEW];

        // The pane's own frame (`rounded-xl border`) is chrome, not a sample.
        expect(
            findRawShapeUtilities(preview, BRAND_SHAPE_OPTIONS).map(
                (hit) => hit.match,
            ),
        ).toEqual(['rounded-xl', 'border']);
        expect(findUnthemedFilledControls(preview)).toEqual([]);
    });

    it('exempts exactly the four reviewed elements', () => {
        const found = Object.fromEntries(
            Object.entries(sources)
                .map(([path, source]): [string, number] => [
                    path,
                    (
                        source.match(
                            /eslint-disable(?:-next-line|-line)?\s[^\n]*konventix\/no-raw-shape-utilities/g,
                        ) ?? []
                    ).length,
                ])
                .filter(([, count]) => count > 0),
        );

        expect(found).toEqual(EXEMPTIONS);
    });
});
