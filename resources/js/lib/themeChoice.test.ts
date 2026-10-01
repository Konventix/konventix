import { describe, expect, it } from 'vitest';
import { storedChoiceId } from './themeChoice';

/**
 * The settings page shows as chosen exactly what the page wears (D-THM-07,
 * Review Focus 2): a stale or withdrawn choice reads as "the site's
 * default", the way pickThemeStylesheet() treats it.
 */
type Selection = Konventix.Platform.Data.ThemeSelectionData;

const preview = {
    accent: 'var(--accent)',
    onAccent: 'var(--on-accent)',
    surface: 'var(--surface)',
    text: 'var(--text)',
    border: 'var(--border)',
    radius: 6,
    shadow: 'soft',
    headingFamily: null,
    headingFontUrl: null,
};

function selection(choice: Selection['choice'], generation = 2): Selection {
    return {
        brandId: 'brand',
        defaultThemeId: 'theme-brand',
        generation,
        options: [
            {
                id: 'theme-brand',
                name: 'SXLan',
                kind: 'brand',
                url: '/a.css',
                preview,
            },
            {
                id: 'theme-retro',
                name: 'Retro 90s',
                kind: 'catalogue',
                url: '/b.css',
                preview,
            },
        ],
        choice,
    };
}

describe('storedChoiceId', () => {
    it('is null without a selection or without a choice', () => {
        expect(storedChoiceId(null)).toBeNull();
        expect(storedChoiceId(selection(null))).toBeNull();
    });

    it('is the stored theme while it is offered and current', () => {
        expect(
            storedChoiceId(
                selection({ themeId: 'theme-retro', generation: 2 }),
            ),
        ).toBe('theme-retro');
    });

    it('is null for a choice from before a reset, even of the default theme', () => {
        expect(
            storedChoiceId(
                selection({ themeId: 'theme-brand', generation: 1 }),
            ),
        ).toBeNull();
    });

    it('is null for a theme the brand no longer offers', () => {
        expect(
            storedChoiceId(selection({ themeId: 'theme-gone', generation: 2 })),
        ).toBeNull();
    });
});
