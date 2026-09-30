import { describe, expect, it } from 'vitest';
import { searchableTerm } from '@/lib/userSearch';

describe('searchableTerm', () => {
    it('refuses anything shorter than two characters', () => {
        expect(searchableTerm('')).toBeNull();
        expect(searchableTerm('a')).toBeNull();
        expect(searchableTerm('  a  ')).toBeNull();
    });

    it('trims and returns a term of two or more characters', () => {
        expect(searchableTerm(' ab ')).toBe('ab');
        expect(searchableTerm('Mona Member')).toBe('Mona Member');
    });
});
