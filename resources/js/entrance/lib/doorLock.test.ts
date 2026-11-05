import { describe, expect, it } from 'vitest';
import vectors from '../../../../app-modules/admission/tests/fixtures/door-lock-vector.json';
import {
    MAX_TRIES,
    NO_ATTEMPTS,
    WAIT_MS,
    derive,
    isAttempts,
    isLockConfig,
    isPinShape,
    recordWrongTry,
    sameLock,
    verifyPin,
    waitRemainingMs,
} from './doorLock';
import type { LockConfig } from './doorLock';

/**
 * The tablet's half of the PIN lock's hash (#657, D-LCK-03). The vectors file
 * is the very file `EntranceDeviceLockTest` (Pest) reads: one fixed vector
 * that PHP's `hash_pbkdf2` and the door's `crypto.subtle` must both produce.
 */
function config(over: Partial<LockConfig> = {}): LockConfig {
    const v = vectors.vectors[0];

    return {
        salt: v.salt,
        iterations: v.iterations,
        hash: v.hash,
        idle_seconds: 300,
        ...over,
    };
}

describe('the hash the door verifies', () => {
    it.each(vectors.vectors)(
        'derives the PHP vector for PIN $pin at $iterations rounds',
        async (vector) => {
            expect(
                await derive(vector.pin, vector.salt, vector.iterations),
            ).toBe(vector.hash);
        },
    );

    it('accepts the right PIN and nothing else', async () => {
        expect(await verifyPin('123456', config())).toBe(true);
        expect(await verifyPin('123457', config())).toBe(false);
        // Different shape never reaches the key derivation.
        expect(await verifyPin('12', config())).toBe(false);
        expect(await verifyPin('12345678901', config())).toBe(false);
        expect(await verifyPin('12a456', config())).toBe(false);
    });

    it('takes the iteration count from the config, so a later change works', async () => {
        const fast = vectors.vectors[0];
        const slow = vectors.vectors[1];

        expect(
            await verifyPin(slow.pin, {
                salt: slow.salt,
                iterations: slow.iterations,
                hash: slow.hash,
                idle_seconds: 0,
            }),
        ).toBe(true);
        // The same hash does not verify under another count.
        expect(await verifyPin(fast.pin, config({ iterations: 999 }))).toBe(
            false,
        );
    });
});

describe('what counts as a lock config', () => {
    it('accepts the server shape', () => {
        expect(isLockConfig(config())).toBe(true);
        expect(isLockConfig(config({ idle_seconds: 0 }))).toBe(true);
    });

    it.each([
        [null],
        ['x'],
        [{}],
        [{ ...config(), salt: 'xyz' }],
        [{ ...config(), salt: 'abc' }],
        [{ ...config(), hash: '' }],
        [{ ...config(), iterations: 0 }],
        [{ ...config(), iterations: 1.5 }],
        [{ ...config(), iterations: 900_000_000 }],
        [{ ...config(), idle_seconds: -1 }],
        [{ ...config(), idle_seconds: 'soon' }],
    ])('rejects %j so that a bad config never locks anyone in', (value) => {
        expect(isLockConfig(value)).toBe(false);
    });

    it('compares configs by content', () => {
        expect(sameLock(config(), config())).toBe(true);
        expect(sameLock(config(), config({ hash: 'ab' }))).toBe(false);
        expect(sameLock(config(), null)).toBe(false);
        expect(sameLock(null, null)).toBe(true);
    });

    it('knows a PIN by its shape: 4 to 8 digits', () => {
        expect(['1234', '12345678', '0000'].every(isPinShape)).toBe(true);
        expect(['123', '123456789', '12 34', '', 'abcd'].some(isPinShape)).toBe(
            false,
        );
    });

    it('recognises stored attempts', () => {
        expect(isAttempts({ failures: 1, until: 0 })).toBe(true);
        expect(isAttempts({ failures: 'x' })).toBe(false);
        expect(isAttempts(null)).toBe(false);
    });
});

describe('the wait after wrong tries (D-LCK-09)', () => {
    it('counts four wrong tries and starts a 30 second wait on the fifth', () => {
        let attempts = { ...NO_ATTEMPTS };

        for (let i = 1; i < MAX_TRIES; i += 1) {
            attempts = recordWrongTry(attempts, 1_000);
            expect(waitRemainingMs(attempts, 1_000)).toBe(0);
        }

        attempts = recordWrongTry(attempts, 1_000);

        expect(MAX_TRIES).toBe(5);
        expect(WAIT_MS).toBe(30_000);
        expect(waitRemainingMs(attempts, 1_000)).toBe(30_000);
        expect(waitRemainingMs(attempts, 16_000)).toBe(15_000);
        expect(waitRemainingMs(attempts, 31_000)).toBe(0);
        // The count starts again once the wait is booked.
        expect(attempts.failures).toBe(0);
    });
});
