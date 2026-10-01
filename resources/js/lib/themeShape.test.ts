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

    it('declares only the changed fields, every overlay shadow at once', () => {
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
            '--controls-flat-border-width': '2px',
            '--controls-flat-border-color': 'var(--border)',
            '--overlays-shadow': '4px 4px 0 0 var(--text)',
            '--overlays-shadow-menu': '4px 4px 0 0 var(--text)',
            '--overlays-shadow-flyout': '4px 4px 0 0 var(--text)',
            '--overlays-shadow-toast': '4px 4px 0 0 var(--text)',
        });
    });

    it('carries a changed control border and a hard shadow onto flat controls and surfaces', () => {
        const shape = cloneShape(defaults);
        shape.controls = {
            ...shape.controls,
            radius: 0,
            borderWidth: 2,
            shadow: 'hard',
        };
        shape.surfaces = {
            ...shape.surfaces,
            radius: 0,
            borderWidth: 3,
            shadow: 'hard',
        };

        // Derivation: ThemeStylesheetTest's Retro 90s fixture.
        expect(shapeVariables(shape, defaults)).toEqual({
            '--controls-radius': '0px',
            '--controls-border-width': '2px',
            '--controls-shadow': '2px 2px 0 0 var(--text)',
            '--controls-flat-border-width': '2px',
            '--controls-flat-border-color': 'var(--border)',
            '--controls-flat-shadow': '2px 2px 0 0 var(--text)',
            '--surfaces-radius': '0px',
            '--surfaces-border-width': '3px',
            '--surfaces-shadow': '3px 3px 0 0 var(--text)',
            '--surfaces-flat-shadow': '3px 3px 0 0 var(--text)',
        });
    });

    it('leaves flat elements flat for a soft or no shadow and for a removed border', () => {
        const shape = cloneShape(defaults);
        shape.controls = { ...shape.controls, borderWidth: 0, shadow: 'none' };
        shape.surfaces = { ...shape.surfaces, borderStyle: 'dashed' };

        expect(shapeVariables(shape, defaults)).toEqual({
            '--controls-border-width': '0px',
            '--controls-shadow': '0 0 #0000',
            '--surfaces-border-style': 'dashed',
        });
    });

    it('gives flat controls the new border for a border-only restyle', () => {
        const shape = cloneShape(defaults);
        shape.controls = { ...shape.controls, borderStyle: 'dashed' };

        expect(shapeVariables(shape, defaults)).toEqual({
            '--controls-border-style': 'dashed',
            '--controls-flat-border-width': '1px',
            '--controls-flat-border-color': 'var(--border)',
        });
    });

    it('leaves flat controls borderless for style none with a changed width', () => {
        const shape = cloneShape(defaults);
        shape.controls = {
            ...shape.controls,
            borderStyle: 'none',
            borderWidth: 3,
        };

        expect(shapeVariables(shape, defaults)).toEqual({
            '--controls-border-width': '3px',
            '--controls-border-style': 'none',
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
