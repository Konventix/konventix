import { beforeEach, describe, expect, it, vi } from 'vitest';

const activeLanguage = vi.hoisted(() => ({ value: 'de' }));

vi.mock('laravel-vue-i18n', () => ({
    getActiveLanguage: () => activeLanguage.value,
}));

import { formatScore } from './scoreValue';

describe('formatScore', () => {
    beforeEach(() => {
        activeLanguage.value = 'de';
    });

    it('prints a dash and no unit for an entrant without a verified score', () => {
        expect(formatScore(null, 's', 2)).toBe('—');
    });

    it('prints the stage’s decimals with a decimal comma in German', () => {
        // 61.5 at two places is 61,50; at none it rounds half up to 62.
        expect(formatScore(61.5, 's', 2)).toBe('61,50 s');
        expect(formatScore(61.5, 'Punkte', 0)).toBe('62 Punkte');
    });

    it('groups thousands the German way', () => {
        // de-DE groups with a point: 1234.5 at one place is 1.234,5.
        expect(formatScore(1234.5, 'Punkte', 1)).toBe('1.234,5 Punkte');
    });

    it('prints up to three places without a setting', () => {
        expect(formatScore(41.9, 's')).toBe('41,9 s');
    });

    it('prints the stage’s decimals with a decimal point in English', () => {
        activeLanguage.value = 'en';

        expect(formatScore(61.5, 's', 2)).toBe('61.50 s');
        expect(formatScore(1234.5, 'Punkte', 1)).toBe('1,234.5 Punkte');
    });
});
