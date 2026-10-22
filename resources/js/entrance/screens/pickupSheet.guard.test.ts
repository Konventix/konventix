import { describe, expect, it } from 'vitest';

// Vite's raw import, as lib/i18n.ts does: the test tsconfig has no Node types for `node:fs`.
const sources = import.meta.glob<string>(
    ['./PickupSheet.vue', '../lib/pickup.ts', '../lib/useDoorPickup.ts'],
    { eager: true, query: '?raw', import: 'default' },
);

const sheet = sources['./PickupSheet.vue'];

describe('the pickup mode keeps orders on the screen only (ADR-0033 as amended, ADR-0087 point 6)', () => {
    it('reads all three files', () => {
        expect(Object.keys(sources)).toHaveLength(3);
    });

    it.each(Object.entries(sources))(
        '%s reaches no browser storage',
        (_, source) => {
            expect(source).not.toMatch(
                /indexedDB|localStorage|sessionStorage|caches\.|navigator\.storage/,
            );
        },
    );

    it.each(Object.entries(sources))(
        '%s imports the store and the queue only for types',
        (_, source) => {
            const runtimeStoreImports = source
                .split('\n')
                .filter(
                    (line) =>
                        /^import\b/.test(line) && !/^import type\b/.test(line),
                )
                .filter((line) =>
                    /lib\/(store|queue)|\.\/(store|queue)'/.test(line),
                );

            expect(runtimeStoreImports).toEqual([]);
        },
    );

    it.each(Object.entries(sources))(
        '%s calls no store writer by name',
        (_, source) => {
            expect(source).not.toMatch(
                /\b(putState|bufferScan|putHistory|markHistorySynced|putDeltaEntry|putConditions|enqueue)\b/,
            );
        },
    );

    it('clears the order when it goes away and when the page is hidden', () => {
        expect(sheet).toMatch(/onBeforeUnmount/);
        expect(sheet).toMatch(/view\.value = null/);
        expect(sheet).toMatch(/visibilitychange/);
    });
});
