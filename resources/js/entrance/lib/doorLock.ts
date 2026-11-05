/**
 * The door's own PIN lock (#657, D-LCK-01..10): the pure parts. The server
 * hands the door a salt, an iteration count and a PBKDF2-HMAC-SHA256 hash
 * (`Admission\Doors\DeviceLockHash`); the door derives the same from what was
 * typed with `crypto.subtle` and compares. Nothing here talks to the network
 * or to IndexedDB.
 *
 * This runs offline on the tablet, so whoever holds the tablet holds the salt
 * and the hash too and can try PINs outside this screen. It is a barrier
 * against accidents and casual misuse, not strong security (D-LCK-02).
 */

/** What the delta says about the lock; `null` there means "no lock". */
export type LockConfig = {
    /** Hex of the per-device random salt. */
    salt: string;
    /** PBKDF2 rounds, sent along so the server can raise them later. */
    iterations: number;
    /** Hex of the 32-byte derived key. */
    hash: string;
    /** Idle time before the door locks itself; 0 = never. */
    idle_seconds: number;
};

/** What the door remembers of wrong tries; both survive a reload. */
export type Attempts = {
    failures: number;
    /** Epoch ms until which no try is accepted; 0 = no wait. */
    until: number;
};

export const PIN_MIN_DIGITS = 4;
export const PIN_MAX_DIGITS = 8;
/** Wrong tries before the wait (D-LCK-09). */
export const MAX_TRIES = 5;
export const WAIT_MS = 30_000;

/** A hostile or corrupt count must not freeze the tablet. */
const MAX_ITERATIONS = 5_000_000;

export const NO_ATTEMPTS: Attempts = { failures: 0, until: 0 };

const HEX = /^[0-9a-f]+$/i;

/**
 * Whether a stored or received value is a usable lock config. Anything else
 * is treated as "no lock" by the caller, never as "locked forever".
 */
export function isLockConfig(value: unknown): value is LockConfig {
    if (typeof value !== 'object' || value === null) {
        return false;
    }

    const v = value as Record<string, unknown>;

    return (
        typeof v.salt === 'string' &&
        v.salt.length > 0 &&
        v.salt.length % 2 === 0 &&
        HEX.test(v.salt) &&
        typeof v.hash === 'string' &&
        v.hash.length > 0 &&
        HEX.test(v.hash) &&
        Number.isInteger(v.iterations) &&
        (v.iterations as number) >= 1 &&
        (v.iterations as number) <= MAX_ITERATIONS &&
        Number.isFinite(v.idle_seconds) &&
        (v.idle_seconds as number) >= 0
    );
}

export function isAttempts(value: unknown): value is Attempts {
    if (typeof value !== 'object' || value === null) {
        return false;
    }

    const v = value as Record<string, unknown>;

    return Number.isFinite(v.failures) && Number.isFinite(v.until);
}

export function sameLock(a: LockConfig | null, b: LockConfig | null): boolean {
    return (
        a === b ||
        (a !== null &&
            b !== null &&
            a.salt === b.salt &&
            a.hash === b.hash &&
            a.iterations === b.iterations &&
            a.idle_seconds === b.idle_seconds)
    );
}

/** `crypto.subtle` only exists in secure contexts (HTTPS, localhost). */
export function lockSupported(): boolean {
    return (
        typeof globalThis.crypto !== 'undefined' &&
        typeof globalThis.crypto.subtle !== 'undefined'
    );
}

export function isPinShape(pin: string): boolean {
    return (
        /^[0-9]+$/.test(pin) &&
        pin.length >= PIN_MIN_DIGITS &&
        pin.length <= PIN_MAX_DIGITS
    );
}

function hexToBytes(hex: string): Uint8Array<ArrayBuffer> {
    const bytes = new Uint8Array(new ArrayBuffer(hex.length / 2));

    for (let i = 0; i < bytes.length; i += 1) {
        bytes[i] = Number.parseInt(hex.slice(i * 2, i * 2 + 2), 16);
    }

    return bytes;
}

function bytesToHex(bytes: Uint8Array): string {
    return Array.from(bytes, (b) => b.toString(16).padStart(2, '0')).join('');
}

/** PBKDF2-HMAC-SHA256, 32 bytes, the salt as the bytes its hex spells. */
export async function derive(
    pin: string,
    saltHex: string,
    iterations: number,
): Promise<string> {
    const key = await globalThis.crypto.subtle.importKey(
        'raw',
        new TextEncoder().encode(pin),
        'PBKDF2',
        false,
        ['deriveBits'],
    );
    const bits = await globalThis.crypto.subtle.deriveBits(
        {
            name: 'PBKDF2',
            hash: 'SHA-256',
            salt: hexToBytes(saltHex),
            iterations,
        },
        key,
        256,
    );

    return bytesToHex(new Uint8Array(bits));
}

/** Compares without stopping at the first difference. */
function sameHex(a: string, b: string): boolean {
    const x = a.toLowerCase();
    const y = b.toLowerCase();
    let diff = x.length ^ y.length;

    for (let i = 0; i < Math.max(x.length, y.length); i += 1) {
        diff |= (x.charCodeAt(i) || 0) ^ (y.charCodeAt(i) || 0);
    }

    return diff === 0;
}

export async function verifyPin(
    pin: string,
    config: LockConfig,
): Promise<boolean> {
    if (!isPinShape(pin)) {
        return false;
    }

    return sameHex(
        await derive(pin, config.salt, config.iterations),
        config.hash,
    );
}

/** Milliseconds still to wait before the next try; 0 when a try is allowed. */
export function waitRemainingMs(attempts: Attempts, now: number): number {
    return Math.max(0, attempts.until - now);
}

/**
 * Books one wrong try. The fifth starts the wait and the count begins again
 * afterwards, so a patient guesser gets five tries per half minute, no more.
 */
export function recordWrongTry(attempts: Attempts, now: number): Attempts {
    const failures = attempts.failures + 1;

    return failures >= MAX_TRIES
        ? { failures: 0, until: now + WAIT_MS }
        : { failures, until: attempts.until };
}
