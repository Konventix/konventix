import { describe, expect, it, vi } from 'vitest';
import {
    fromTriState,
    roleOptionLabel,
    sourceText,
    toTriState,
} from './consoleOidc';

vi.mock('laravel-vue-i18n', () => ({ trans: (key: string) => key }));

describe('consoleOidc', () => {
    it('round-trips the three switch states', () => {
        expect(
            [null, true, false].map((value) => fromTriState(toTriState(value))),
        ).toEqual([null, true, false]);
        expect(toTriState(null)).toBe('');
    });

    it('names where a value comes from', () => {
        expect(sourceText('database')).toBe('Set here');
        expect(sourceText('environment')).toBe('From the configuration');
        expect(sourceText('none')).toBe('Not set');
    });

    it('labels operator and brand roles', () => {
        expect(
            roleOptionLabel({
                id: 'r1',
                name: 'Admin',
                brandId: null,
                brandName: null,
            }),
        ).toBe('Admin (Operator)');
        expect(
            roleOptionLabel({
                id: 'r2',
                name: 'Crew',
                brandId: 'b1',
                brandName: 'SXLAN',
            }),
        ).toBe('Crew (SXLAN)');
    });
});
