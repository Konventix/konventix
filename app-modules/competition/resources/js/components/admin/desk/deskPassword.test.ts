import { describe, expect, it } from 'vitest';
import { displayPassword } from './deskPassword';

describe('desk join password', () => {
    it('masks the password until it is revealed, without leaking its length', () => {
        expect(displayPassword('sxlan-4711', false)).toBe('••••••••');
        expect(displayPassword('x', false)).toBe('••••••••');
        expect(displayPassword('sxlan-4711', true)).toBe('sxlan-4711');
    });
});
