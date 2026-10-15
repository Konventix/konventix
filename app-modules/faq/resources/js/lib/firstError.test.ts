import { describe, expect, it } from 'vitest';
import { firstError } from './firstError';

describe('firstError', () => {
    it('returns the first message of the bag', () => {
        expect(firstError({ ids: 'The list changed.', other: 'x' })).toBe(
            'The list changed.',
        );
    });

    it('skips empty messages and returns null for an empty bag', () => {
        expect(firstError({ a: '', b: 'Second' })).toBe('Second');
        expect(firstError({})).toBeNull();
    });
});
