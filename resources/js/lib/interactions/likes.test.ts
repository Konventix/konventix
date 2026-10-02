import { describe, expect, it } from 'vitest';
import { settled, toggled } from './likes';

describe('likes', () => {
    it('toggles optimistically and never below zero', () => {
        expect(toggled({ count: 3, reacted: false })).toEqual({
            count: 4,
            reacted: true,
        });
        expect(toggled({ count: 0, reacted: true })).toEqual({
            count: 0,
            reacted: false,
        });
    });

    it('takes the server answer, or rolls back without one', () => {
        expect(
            settled({ count: 3, reacted: false }, { count: 9, reacted: true }),
        ).toEqual({ count: 9, reacted: true });
        expect(settled({ count: 3, reacted: false }, null)).toEqual({
            count: 3,
            reacted: false,
        });
    });
});
