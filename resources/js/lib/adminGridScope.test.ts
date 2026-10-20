import { describe, expect, it } from 'vitest';

/**
 * GitLab #545: a grid with only breakpoint columns (`grid xl:grid-cols-3`)
 * has one implicit `auto` track below the breakpoint, and that track is as
 * wide as its widest child's min-content. A table or an unbroken reference
 * then pushes the whole console page wider than the phone, and
 * AdminLayout's `overflow-x-hidden` clips it. A base `grid-cols-1` makes the
 * track `minmax(0, 1fr)` so the table scrolls inside its own card.
 */
const sources = import.meta.glob<string>(
    [
        '/resources/js/pages/admin/**/*.vue',
        '/app-modules/*/resources/js/pages/admin/**/*.vue',
    ],
    { query: '?raw', import: 'default', eager: true },
);

describe('admin page grids', () => {
    it('gives every breakpoint-only grid a base grid-cols-*', () => {
        expect(Object.keys(sources).length).toBeGreaterThan(50);

        const offenders: string[] = [];

        for (const [file, source] of Object.entries(sources)) {
            for (const match of source.matchAll(/class="([^"]*)"/g)) {
                const classes = match[1].split(/\s+/);
                const isGrid = classes.some(
                    (c) => c === 'grid' || /^(sm|md|lg|xl|2xl):grid$/.test(c),
                );
                const hasBreakpointColumns = classes.some((c) =>
                    /^(sm|md|lg|xl|2xl):grid-cols-/.test(c),
                );
                const hasBase = classes.some((c) => c.startsWith('grid-cols-'));

                if (isGrid && hasBreakpointColumns && !hasBase) {
                    offenders.push(`${file}: ${match[1]}`);
                }
            }
        }

        expect(offenders, 'add a base grid-cols-1').toEqual([]);
    });
});
