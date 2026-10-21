import { Puzzle } from '@lucide/vue';
import type { Component } from 'vue';

/**
 * Icon identifiers a module's `NavigationItem` may send, for both shells.
 *
 * A module contributes navigation from PHP (ADR-0003), so it names an icon
 * rather than importing a component — this registry is the only place that
 * turns the name back into one. The names are module-owned: each module
 * declares the Lucide icons its own entries use in
 * `app-modules/<module>/resources/js/navIcons.ts` (`export const navIcons`)
 * and this file collects them, so a feature that needs a new icon edits its
 * own module and never the shell. The collection is an eager glob, so it
 * costs what the old central map cost: the named icons, tree-shaken, and one
 * object merge at load.
 *
 * In the console's collapsed sidebar the icon is all there is, so every
 * console entry names an icon of its own that a module registers (#320);
 * `navIcons.test.ts` reads the providers and fails on an unknown name, on
 * two console entries sharing one, on an icon a module registers without
 * naming it, and on one name pointing at two icons.
 */
const moduleIcons = import.meta.glob<Record<string, Component>>(
    '/app-modules/*/resources/js/navIcons.ts',
    { eager: true, import: 'navIcons' },
);

const iconMap: Record<string, Component> = Object.assign(
    {},
    ...Object.values(moduleIcons),
);

/** Unknown identifiers fall back to a generic mark rather than nothing. */
export function iconFor(icon: string | null): Component {
    return (icon !== null && iconMap[icon]) || Puzzle;
}
