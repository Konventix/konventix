import { describe, expect, it } from 'vitest';
import { codeAction } from './codeAction';

describe('codeAction', () => {
    it.each([
        [null, false, 'process'],
        ['green', false, 'close-and-process'],
        ['yellow', false, 'ignore'],
        ['red', false, 'ignore'],
        [null, true, 'ignore'],
        ['green', true, 'ignore'],
    ] as const)('verdict %s, handling %s -> %s', (kind, handling, expected) => {
        expect(codeAction(kind, handling)).toBe(expected);
    });
});
