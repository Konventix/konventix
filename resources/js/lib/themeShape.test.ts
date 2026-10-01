import { describe, expect, it } from 'vitest';
import { cloneShape, shapeVariables } from './themeShape';

/**
 * The editor's preview must show what the compiled file will declare, so
 * this mirrors ThemeStylesheetTest's shape fixture exactly.
 */
type Shape = Konventix.Platform.Data.ThemeShapeData;

const defaults: Shape = {
    controls: {
        radius: 6,
        borderWidth: 1,
        borderStyle: 'solid',
        shadow: 'soft',
        shadowX: 2,
        shadowY: 2,
        shadowColor: 'text',
    },
    surfaces: {
        radius: 12,
        borderWidth: 1,
        borderStyle: 'solid',
        shadow: 'soft',
        shadowX: 3,
        shadowY: 3,
        shadowColor: 'text',
    },
    overlays: {
        radius: 8,
        borderWidth: 1,
        borderStyle: 'solid',
        shadow: 'soft',
        shadowX: 4,
        shadowY: 4,
        shadowColor: 'text',
    },
};

describe('shapeVariables', () => {
    it('declares nothing for the platform defaults', () => {
        expect(shapeVariables(cloneShape(defaults), defaults)).toEqual({});
    });

    it('declares only the changed fields, both overlay shadows at once', () => {
        const shape = cloneShape(defaults);
        shape.controls = {
            ...shape.controls,
            radius: 0,
            borderWidth: 2,
            shadow: 'none',
        };
        shape.overlays = {
            ...shape.overlays,
            shadow: 'hard',
            shadowX: 4,
            shadowY: 4,
            shadowColor: 'text',
        };

        // Derivation: the same declarations ThemeStylesheetTest expects.
        expect(shapeVariables(shape, defaults)).toEqual({
            '--controls-radius': '0px',
            '--controls-border-width': '2px',
            '--controls-shadow': '0 0 #0000',
            '--overlays-shadow': '4px 4px 0 0 var(--text)',
            '--overlays-shadow-menu': '4px 4px 0 0 var(--text)',
        });
    });

    it('writes a changed border style as the keyword', () => {
        const shape = cloneShape(defaults);
        shape.surfaces = { ...shape.surfaces, borderStyle: 'dashed' };

        expect(shapeVariables(shape, defaults)).toEqual({
            '--surfaces-border-style': 'dashed',
        });
    });
});

describe('cloneShape', () => {
    it('copies every group, so editing the copy leaves the source alone', () => {
        const copy = cloneShape(defaults);
        copy.controls.radius = 0;

        expect(defaults.controls.radius).toBe(6);
    });
});
