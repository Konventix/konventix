import { describe, expect, it } from 'vitest';
import { MAX_CODE_LENGTH, codeAction, isOversizedCode } from './codeAction';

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

describe('isOversizedCode', () => {
    it('matches the server per-token maximum (EntranceController scans.*.token max:2048)', () => {
        expect(MAX_CODE_LENGTH).toBe(2048);
    });

    it('lets a code up to the limit through and refuses one character more', () => {
        expect(isOversizedCode('a'.repeat(2048))).toBe(false);
        expect(isOversizedCode('a'.repeat(2049))).toBe(true);
        expect(isOversizedCode('KVX1.k.body.sig')).toBe(false);
    });
});
