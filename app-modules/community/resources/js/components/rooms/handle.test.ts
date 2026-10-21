import { describe, expect, it, vi } from 'vitest';
import { handleLabel } from './handle';

vi.mock('laravel-vue-i18n', () => ({ trans: (key: string) => key }));

/**
 * ADR-0065, D-CMM-09: a room names a person by handle and has no real name
 * to fall back to.
 */
describe('handleLabel', () => {
    it('prints the handle with an @', () => {
        expect(handleLabel('anna')).toBe('@anna');
    });

    it('prints a neutral placeholder for nobody known', () => {
        expect(handleLabel(null)).toBe('Participant');
        expect(handleLabel(undefined)).toBe('Participant');
        expect(handleLabel('')).toBe('Participant');
    });
});
