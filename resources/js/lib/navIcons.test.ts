import { Puzzle } from '@lucide/vue';
import { describe, expect, it } from 'vitest';
import type { Component } from 'vue';
import { iconFor } from './navIcons';

/**
 * #320: collapsed, the console's sidebar shows nothing but icons, so each
 * entry must be recognisable by its icon alone. Two rules pin that: every
 * console entry names an icon `navIcons.ts` knows (an unknown name falls
 * back to the same puzzle piece for all of them), and no two console
 * entries share one.
 *
 * The entries are PHP (`NavigationItem`s in each module's provider,
 * ADR-0003), read here as text through `import.meta.glob` the way
 * `moduleImports.test.ts` reads Vue files.
 *
 * The icons themselves are module-owned: `app-modules/<module>/resources/js/
 * navIcons.ts` exports the Lucide icons that module's entries name, and
 * `navIcons.ts` in this folder collects them. Two rules keep that honest —
 * a module registers only icons its own providers name (a list that outlives
 * its entry is dead weight), and one name is never two different icons (the
 * merge would silently pick one).
 */
const providers = import.meta.glob<string>(
    '/app-modules/*/src/Providers/*.php',
    { query: '?raw', import: 'default', eager: true },
);

const registered = import.meta.glob<Record<string, Component>>(
    '/app-modules/*/resources/js/navIcons.ts',
    { eager: true, import: 'navIcons' },
);

/** `commerce` for `/app-modules/commerce/…`. */
function moduleOf(path: string): string {
    return /^\/app-modules\/([^/]+)\//.exec(path)?.[1] ?? '?';
}

type ConsoleEntry = { module: string; label: string; icon: string | null };

function consoleEntries(): ConsoleEntry[] {
    const entries: ConsoleEntry[] = [];

    for (const source of Object.values(providers)) {
        for (const match of source.matchAll(
            /new NavigationItem\(([\s\S]*?)\n\s*\)/g,
        )) {
            const body = match[1];

            if (!body.includes('NavigationItem::AREA_ADMIN')) {
                continue;
            }

            entries.push({
                module: /module:\s*'([^']+)'/.exec(body)?.[1] ?? '?',
                label: /label:\s*'([^']+)'/.exec(body)?.[1] ?? '?',
                icon: /icon:\s*'([^']+)'/.exec(body)?.[1] ?? null,
            });
        }
    }

    return entries;
}

describe('console navigation icons', () => {
    const entries = consoleEntries();

    it('finds the console entries', () => {
        expect(entries.length).toBeGreaterThan(20);
    });

    it('gives every console entry an icon the map knows', () => {
        const unknown = entries
            .filter((entry) => iconFor(entry.icon) === Puzzle)
            .map((entry) => `${entry.module}: ${entry.label} (${entry.icon})`);

        expect(unknown).toEqual([]);
    });

    it('gives no two console entries the same icon', () => {
        const byIcon = new Map<string, string[]>();

        for (const entry of entries) {
            const key = entry.icon ?? '(none)';
            byIcon.set(key, [...(byIcon.get(key) ?? []), entry.label]);
        }

        const shared = [...byIcon.entries()]
            .filter(([, labels]) => labels.length > 1)
            .map(([icon, labels]) => `${icon}: ${labels.join(', ')}`);

        expect(shared).toEqual([]);
    });

    it('finds the icons the modules register', () => {
        expect(Object.keys(registered).length).toBeGreaterThan(15);
    });

    it('lets a module register only icons its own providers name', () => {
        const named = new Map<string, Set<string>>();

        for (const [path, source] of Object.entries(providers)) {
            const module = moduleOf(path);
            const names = named.get(module) ?? new Set<string>();

            for (const match of source.matchAll(/\bicon:\s*'([^']+)'/g)) {
                names.add(match[1]);
            }

            named.set(module, names);
        }

        const unnamed = Object.entries(registered).flatMap(([path, icons]) =>
            Object.keys(icons)
                .filter((name) => !named.get(moduleOf(path))?.has(name))
                .map((name) => `${moduleOf(path)}: ${name}`),
        );

        expect(unnamed).toEqual([]);
    });

    it('never points one icon name at two different icons', () => {
        const byName = new Map<string, Map<Component, string[]>>();

        for (const [path, icons] of Object.entries(registered)) {
            for (const [name, component] of Object.entries(icons)) {
                const components = byName.get(name) ?? new Map();

                components.set(component, [
                    ...(components.get(component) ?? []),
                    moduleOf(path),
                ]);
                byName.set(name, components);
            }
        }

        const clashes = [...byName.entries()]
            .filter(([, components]) => components.size > 1)
            .map(
                ([name, components]) =>
                    `${name}: ${[...components.values()].map((modules) => modules.join('+')).join(' vs ')}`,
            );

        expect(clashes).toEqual([]);
    });
});
