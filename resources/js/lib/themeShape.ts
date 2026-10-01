/**
 * The browser's copy of the shape half of `Theming\ThemeStylesheet`
 * (ADR-0074): what a theme file declares for a shape, so the editor's
 * preview shows exactly what the brand's pages will wear. Keep the two in
 * step — themeShape.test.ts and ThemeStylesheetTest.php pin the same
 * fixture.
 */
export type ShapeGroupName = 'controls' | 'surfaces' | 'overlays';

type Shape = Konventix.Platform.Data.ThemeShapeData;

export const SHAPE_GROUPS: readonly ShapeGroupName[] = [
    'controls',
    'surfaces',
    'overlays',
];

/** Overlays carry two shadows today — dialogs large, menus medium — and a theme sets both. */
const SHADOW_VARIABLES: Record<ShapeGroupName, readonly string[]> = {
    controls: ['controls-shadow'],
    surfaces: ['surfaces-shadow'],
    overlays: ['overlays-shadow', 'overlays-shadow-menu'],
};

/** Tailwind's own transparent shadow; a bare `none` would break the composed box-shadow list. */
const NO_SHADOW = '0 0 #0000';

export function shapeVariables(
    shape: Shape,
    defaults: Shape,
): Record<string, string> {
    const variables: Record<string, string> = {};

    for (const group of SHAPE_GROUPS) {
        const value = shape[group];
        const base = defaults[group];

        if (value.radius !== base.radius) {
            variables[`--${group}-radius`] = `${value.radius}px`;
        }

        if (value.borderWidth !== base.borderWidth) {
            variables[`--${group}-border-width`] = `${value.borderWidth}px`;
        }

        if (value.borderStyle !== base.borderStyle) {
            variables[`--${group}-border-style`] = value.borderStyle;
        }

        const shadow =
            value.shadow === 'none'
                ? NO_SHADOW
                : value.shadow === 'hard'
                  ? `${value.shadowX}px ${value.shadowY}px 0 0 var(--${value.shadowColor})`
                  : null;

        if (shadow !== null) {
            for (const name of SHADOW_VARIABLES[group]) {
                variables[`--${name}`] = shadow;
            }
        }
    }

    return variables;
}

/**
 * A plain copy for a form: Inertia's `useForm` must not share objects with
 * the page props, and `structuredClone` refuses Vue's reactive proxies.
 */
export function cloneShape(shape: Shape): Shape {
    return {
        controls: { ...shape.controls },
        surfaces: { ...shape.surfaces },
        overlays: { ...shape.overlays },
    };
}
