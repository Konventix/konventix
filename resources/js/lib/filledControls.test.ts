import { describe, expect, it } from 'vitest';
import badgeSource from '../components/ui/badge/index.ts?raw';
import buttonSource from '../components/ui/button/index.ts?raw';

/**
 * Plan "Resolved" 22: filled buttons and badges carry no border and no
 * shadow by default, and a theme's changed control border and hard shadow
 * still reach them through the flat utilities. Read as text: the variant
 * modules import their .vue component, which Vitest (no Vue plugin) does
 * not load.
 */
function variantClasses(source: string, variant: string): string[] {
    const match = new RegExp(`\\b${variant}:\\s*"([^"]*)"`).exec(source);

    return match === null ? [] : match[1].split(' ');
}

describe('filled primitives', () => {
    it.each(['default', 'destructive', 'secondary'])(
        'gives the %s button the flat edge and shadow',
        (variant) => {
            expect(variantClasses(buttonSource, variant)).toEqual(
                expect.arrayContaining([
                    'edge-controls-flat',
                    'shadow-controls-flat',
                ]),
            );
        },
    );

    it.each(['default', 'destructive', 'secondary'])(
        'colours the %s badge’s border only under a theme',
        (variant) => {
            const classes = variantClasses(badgeSource, variant);

            expect(classes).toEqual(
                expect.arrayContaining([
                    'border-controls-flat',
                    'shadow-controls-flat',
                ]),
            );
            expect(classes).not.toContain('border-transparent');
        },
    );

    it('gives the outline badge the flat shadow and leaves the other buttons as they were', () => {
        expect(variantClasses(badgeSource, 'outline')).toContain(
            'shadow-controls-flat',
        );
        expect(variantClasses(buttonSource, 'outline')).toEqual(
            expect.arrayContaining(['edge-controls', 'shadow-controls']),
        );

        for (const variant of ['outline', 'ghost', 'link']) {
            expect(
                variantClasses(buttonSource, variant).filter((name) =>
                    name.endsWith('-flat'),
                ),
            ).toEqual([]);
        }
    });
});
