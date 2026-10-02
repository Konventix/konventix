import { describe, expect, it } from 'vitest';
import { numberLocale } from './numberLocale';

describe('numberLocale', () => {
    it('strips the formal overlay', () => {
        expect(numberLocale('de_formal')).toBe('de');
    });

    it('passes a plain locale through', () => {
        expect(numberLocale('en')).toBe('en');
    });

    it('turns underscores into BCP-47 hyphens', () => {
        expect(numberLocale('pt_BR')).toBe('pt-BR');
    });

    it('falls back to de for empty or unusable input', () => {
        expect(numberLocale('')).toBe('de');
        expect(numberLocale(null)).toBe('de');
        expect(numberLocale(undefined)).toBe('de');
        expect(numberLocale('!!not a locale')).toBe('de');
    });
});
