import { describe, expect, it } from 'vitest';
import { handoutWords, resolveHandout } from './handout';
import type { BadgeHandouts } from './handout';

const none = { label: false, a6: 'none' as const };

function table(overrides: Partial<BadgeHandouts> = {}): BadgeHandouts {
    return {
        types: [
            { id: 'a', name: 'Weekend', label: true, a6: 'printer' },
            { id: 'b', name: 'Day pass', label: true, a6: 'printer' },
        ],
        crew: { label: true, a6: 'none' },
        default: { label: true, a6: 'printer' },
        ...overrides,
    };
}

describe('resolveHandout', () => {
    it('shows nothing without a table, so a door the brand never set up changes nothing', () => {
        expect(
            resolveHandout(null, { crew: false, typeName: null }),
        ).toBeNull();
        expect(
            resolveHandout(undefined, { crew: true, typeName: 'x' }),
        ).toBeNull();
    });

    it('gives crew its own answer', () => {
        expect(resolveHandout(table(), { crew: true, typeName: null })).toEqual(
            { label: true, a6: 'none' },
        );
    });

    it('answers a scan when every type agrees', () => {
        expect(
            resolveHandout(table(), { crew: false, typeName: null }),
        ).toEqual({ label: true, a6: 'printer' });
    });

    it('does not guess for a scan when the types differ, but knows a type by name', () => {
        const mixed = table({
            types: [
                { id: 'a', name: 'Weekend', label: true, a6: 'printer' },
                { id: 'b', name: 'Day pass', ...none },
            ],
        });

        expect(
            resolveHandout(mixed, { crew: false, typeName: null }),
        ).toBeNull();
        expect(
            resolveHandout(mixed, { crew: false, typeName: ' day PASS ' }),
        ).toEqual({ id: 'b', name: 'Day pass', ...none });
    });
});

describe('handoutWords', () => {
    it('says what to hand over, ASCII source words', () => {
        expect(handoutWords(null)).toBeNull();
        expect(handoutWords({ label: true, a6: 'printer' })).toBe(
            'A6 from the printer + label',
        );
        expect(handoutWords({ label: true, a6: 'none' })).toBe('Label only');
        expect(handoutWords({ label: false, a6: 'download' })).toBe(
            'A6 printed by the guest',
        );
        expect(handoutWords(none)).toBe('Nothing to hand out');
    });
});
