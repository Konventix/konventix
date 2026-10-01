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

/** Overlays carry four shadows today — dialogs, menus, the brand bar's flyout, toasts — and a theme sets them all. */
const SHADOW_VARIABLES: Record<ShapeGroupName, readonly string[]> = {
    controls: ['controls-shadow'],
    surfaces: ['surfaces-shadow'],
    overlays: [
        'overlays-shadow',
        'overlays-shadow-menu',
        'overlays-shadow-flyout',
        'overlays-shadow-toast',
    ],
};

/** `ShapeCatalog::FLAT_BORDER_GROUPS`: a changed border here reaches filled controls (plan "Resolved" 22). */
export const FLAT_BORDER_GROUPS: readonly ShapeGroupName[] = ['controls'];

/** `ShapeCatalog::FLAT_SHADOW_GROUPS`: a hard shadow here reaches flat elements. */
export const FLAT_SHADOW_GROUPS: readonly ShapeGroupName[] = [
    'controls',
    'surfaces',
];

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

        // As ThemeStylesheet::flatDeclarations() (plan "Resolved" 22).
        const bordersChanged =
            value.borderWidth !== base.borderWidth ||
            value.borderStyle !== base.borderStyle;
        const bordersShown =
            value.borderWidth > 0 && value.borderStyle !== 'none';

        if (
            FLAT_BORDER_GROUPS.includes(group) &&
            bordersChanged &&
            bordersShown
        ) {
            variables[`--${group}-flat-border-width`] =
                `${value.borderWidth}px`;
            variables[`--${group}-flat-border-color`] = 'var(--border)';
        }

        if (
            FLAT_SHADOW_GROUPS.includes(group) &&
            value.shadow === 'hard' &&
            shadow !== null
        ) {
            variables[`--${group}-flat-shadow`] = shadow;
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
