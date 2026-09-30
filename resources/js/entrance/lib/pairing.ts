import { getDeviceToken, wipeAll } from './store';
import { DeviceRejectedError } from './sync';

/**
 * Pairing on the door client (entrance PWA design §5.1, §6.1, D-ENT-01).
 *
 * The console shows a QR that encodes `https://<brand host>/entrance#pair=<token>`.
 * The fragment never reaches a server log; the app reads it on start, stores
 * the token and removes the fragment from the address bar. The token is what
 * the server generates: 48 random letters and digits.
 */
const TOKEN_PATTERN = /^[A-Za-z0-9_-]{16,128}$/;

/** The token in a `#pair=<token>` fragment, or null when it is absent or malformed. */
export function parsePairFragment(hash: string): string | null {
    const fragment = hash.startsWith('#') ? hash.slice(1) : hash;
    const token = new URLSearchParams(fragment).get('pair');

    return token !== null && TOKEN_PATTERN.test(token) ? token : null;
}

/**
 * What a person pastes on the pairing screen: the whole pairing URL, just its
 * fragment, or the bare token.
 */
export function parsePastedPairing(input: string): string | null {
    const trimmed = input.trim();
    const hashAt = trimmed.indexOf('#');

    if (hashAt >= 0) {
        return parsePairFragment(trimmed.slice(hashAt));
    }

    return TOKEN_PATTERN.test(trimmed) ? trimmed : null;
}

/** Removes a `#pair=` fragment from the address bar without a navigation. */
export function stripPairFragment(): void {
    if (typeof window === 'undefined') {
        return;
    }

    if (
        !new URLSearchParams(window.location.hash.replace(/^#/, '')).has('pair')
    ) {
        return;
    }

    window.history.replaceState(
        null,
        '',
        window.location.pathname + window.location.search,
    );
}

export type Guarded<T> = { revoked: false; value: T } | { revoked: true };

/**
 * What a rejection means for the local state. A 401 is about the token that
 * was sent, not about "whatever is stored now": another tab or window on the
 * same origin may have paired a newer token since (the normal re-pair flow),
 * and wiping then would destroy that pairing.
 *
 * Wipes and returns true only when the rejected token is still the stored
 * one; otherwise wipes nothing and returns false, and the caller should
 * follow the stored pairing instead.
 */
export async function wipeIfRejectedIsCurrent(
    rejectedToken: string,
    readStoredToken: () => Promise<string | null> = getDeviceToken,
    wipe: () => Promise<void> = wipeAll,
): Promise<boolean> {
    if ((await readStoredToken()) !== rejectedToken) {
        return false;
    }

    await wipe();

    return true;
}

/**
 * Runs network work for a paired device. A `DeviceRejectedError` (any 401)
 * is handed to `onRejected` with the rejected token, and reported as
 * `{ revoked: true }`. `onRejected` decides whether that token is still this
 * device's (see `wipeIfRejectedIsCurrent`). Any other failure — a dead
 * network is the normal state of a door — is rethrown untouched and wipes
 * nothing.
 *
 * Unsynced scans die with the wipe. That is by design (the device is no
 * longer trusted); the console log still shows everything that did sync.
 */
export async function guardDevice<T>(
    work: () => Promise<T>,
    onRejected: (rejectedToken: string) => Promise<void> = async (token) => {
        await wipeIfRejectedIsCurrent(token);
    },
): Promise<Guarded<T>> {
    try {
        return { revoked: false, value: await work() };
    } catch (error) {
        if (error instanceof DeviceRejectedError) {
            await onRejected(error.token);

            return { revoked: true };
        }

        throw error;
    }
}

/** The token a pairing QR carries: `https://<host>/entrance#pair=<token>`. */
export function pairingTokenFromScan(scanned: string): string | null {
    try {
        return parsePairFragment(new URL(scanned).hash);
    } catch {
        return null; // not a URL at all: a ticket code, or noise
    }
}

/**
 * What to do with a rejection (401) of `rejectedToken`, given the token this
 * window holds in memory and whether a revocation is already running.
 * Several requests are in flight at the door, so one revoked device produces
 * several 401s: only the first may wipe and show the notice. Once this window
 * has moved off the token (in memory it is `null` after the reset), a late
 * rejection of it is old news and must not replace the notice with a blank
 * pairing screen.
 */
export function revocationAction(
    rejectedToken: string,
    inMemoryToken: string | null,
    revoking: boolean,
): 'handle' | 'join' | 'ignore' {
    if (rejectedToken !== inMemoryToken) {
        return 'ignore';
    }

    return revoking ? 'join' : 'handle';
}

/**
 * After a rejection that wiped nothing because the stored token is not the
 * rejected one: with nothing stored at all the wipe already happened (keep
 * the notice); with a newer token stored another window paired (follow it).
 */
export function afterUnwiped(
    storedToken: string | null,
): 'keep-notice' | 'follow-stored' {
    return storedToken === null ? 'keep-notice' : 'follow-stored';
}
