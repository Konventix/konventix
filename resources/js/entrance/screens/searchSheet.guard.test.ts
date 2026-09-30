import { describe, expect, it } from 'vitest';

// Vite's raw import, as lib/i18n.ts does: the test tsconfig has no Node types for `node:fs`.
const source = Object.values(
    import.meta.glob<string>('./SearchSheet.vue', {
        eager: true,
        query: '?raw',
        import: 'default',
    }),
)[0];

describe('SearchSheet keeps attendee names on the screen only (ADR-0033, 2026-09-30 amendment)', () => {
    it('reaches no browser storage', () => {
        expect(source).not.toMatch(
            /indexedDB|localStorage|sessionStorage|caches\.|navigator\.storage/,
        );
    });

    it('imports the store only for types', () => {
        const runtimeStoreImports = source
            .split('\n')
            .filter(
                (line) =>
                    /^import\b/.test(line) && !/^import type\b/.test(line),
            )
            .filter((line) => /lib\/(store|queue)/.test(line));

        expect(runtimeStoreImports).toEqual([]);
    });

    it('calls no store writer by name', () => {
        expect(source).not.toMatch(
            /\b(putState|bufferScan|putHistory|markHistorySynced|putDeltaEntry|putConditions|enqueue)\b/,
        );
    });

    it('clears what it shows when it goes away', () => {
        expect(source).toMatch(/onBeforeUnmount/);
        expect(source).toMatch(/results\.value = \[\]/);
    });
});
