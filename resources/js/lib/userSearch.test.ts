import { describe, expect, it } from 'vitest';
import {
    createLatestGuard,
    searchableTerm,
    termStillCurrent,
} from '@/lib/userSearch';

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

describe('termStillCurrent', () => {
    it('holds only while the input still yields the queued term', () => {
        expect(termStillCurrent('ab', ' ab ')).toBe(true);
        expect(termStillCurrent('ab', 'a')).toBe(false);
        expect(termStillCurrent('ab', 'abc')).toBe(false);
        expect(termStillCurrent('ab', '')).toBe(false);
    });
});

describe('createLatestGuard', () => {
    it('lets only the newest ticket apply', () => {
        const guard = createLatestGuard();
        const first = guard.begin();
        const second = guard.begin();

        expect(guard.isLatest(first)).toBe(false);
        expect(guard.isLatest(second)).toBe(true);
    });

    it('retires in-flight tickets on invalidate', () => {
        const guard = createLatestGuard();
        const ticket = guard.begin();
        guard.invalidate();

        expect(guard.isLatest(ticket)).toBe(false);
    });
});
