import { describe, expect, it } from 'vitest';
import {
    findRawShapeUtilities,
    konventixPlugin,
} from '../../../contrib/eslint/konventix-plugin.js';

/**
 * D-THM-11: the themed primitives draw shape only through their group
 * tokens. The rule reads raw source text like the palette rule does; the
 * last test runs it over the migrated files themselves, so a regression
 * fails here as well as in `npm run lint`.
 */
const guarded = import.meta.glob<string>(
    '/resources/js/components/ui/{alert,badge,button,card,checkbox,combobox,dialog,dropdown-menu,input,select,sheet,textarea,tooltip}/*.{vue,ts}',
    { query: '?raw', import: 'default', eager: true },
);

describe('findRawShapeUtilities', () => {
    it('flags raw radius, border width and style, and shadow utilities, variants included', () => {
        const text =
            "'rounded-md border shadow-xs sm:rounded-lg border-b border-2 border-dashed rounded-[4px] shadow'";

        expect(findRawShapeUtilities(text).map((hit) => hit.match)).toEqual([
            'rounded-md',
            'border',
            'shadow-xs',
            'rounded-lg',
            'border-b',
            'border-2',
            'border-dashed',
            'rounded-[4px]',
            'shadow',
        ]);
    });

    it('lets group tokens, border colours, the border reset and selector strings through', () => {
        const text =
            "'rounded-controls edge-surfaces shadow-overlays-menu sm:rounded-overlays border-input border-transparent focus-visible:border-ring aria-invalid:border-destructive border-border file:border-0 [.border-b]:pb-6 transition-[color,box-shadow]'";

        expect(findRawShapeUtilities(text)).toEqual([]);
    });

    it('keeps every migrated primitive on group tokens', () => {
        expect(Object.keys(guarded).length).toBeGreaterThan(20);

        for (const [file, source] of Object.entries(guarded)) {
            expect(findRawShapeUtilities(source), file).toEqual([]);
        }
    });

    it('registers the rule beside the palette rule', () => {
        expect(Object.keys(konventixPlugin.rules)).toEqual([
            'no-palette-colors',
            'no-raw-shape-utilities',
        ]);
    });
});
