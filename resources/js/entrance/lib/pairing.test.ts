import { afterEach, describe, expect, it, vi } from 'vitest';
import {
    afterUnwiped,
    guardDevice,
    parsePairFragment,
    parsePastedPairing,
    pairingTokenFromScan,
    revocationAction,
    wipeIfRejectedIsCurrent,
} from './pairing';
import { DeviceRejectedError, EntranceApi } from './sync';

/**
 * Pairing (entrance PWA design §5.1, §6.1): the token arrives in a URL
 * fragment or a paste, and any 401 — revoked, expired or never valid — wipes
 * the device and tells the caller, so the tablet can say "revoked" instead
 * of showing a blank pairing screen.
 */
const TOKEN = 'Abc123Def456Ghi789Jkl012Mno345Pqr678Stu901Vwx234';

afterEach(() => {
    vi.unstubAllGlobals();
});

describe('parsePairFragment', () => {
    it('reads the token out of a #pair= fragment', () => {
        expect(parsePairFragment(`#pair=${TOKEN}`)).toBe(TOKEN);
        expect(parsePairFragment(`pair=${TOKEN}`)).toBe(TOKEN);
        expect(parsePairFragment(`#other=1&pair=${TOKEN}`)).toBe(TOKEN);
    });

    it('rejects an absent, empty, short or malformed token', () => {
        expect(parsePairFragment('')).toBeNull();
        expect(parsePairFragment('#')).toBeNull();
        expect(parsePairFragment('#pair=')).toBeNull();
        expect(parsePairFragment('#pair=short')).toBeNull();
        expect(parsePairFragment(`#pair=${TOKEN}%20x`)).toBeNull();
        expect(parsePairFragment(`#pair=<script>${TOKEN}`)).toBeNull();
        expect(parsePairFragment(`#token=${TOKEN}`)).toBeNull();
    });
});

describe('parsePastedPairing', () => {
    it('accepts the whole pairing URL, its fragment, or the bare token', () => {
        expect(
            parsePastedPairing(`https://sxlan.example/entrance#pair=${TOKEN}`),
        ).toBe(TOKEN);
        expect(parsePastedPairing(`  #pair=${TOKEN}\n`)).toBe(TOKEN);
        expect(parsePastedPairing(` ${TOKEN} `)).toBe(TOKEN);
    });

    it('rejects anything else', () => {
        expect(parsePastedPairing('')).toBeNull();
        expect(parsePastedPairing('hello world')).toBeNull();
        expect(parsePastedPairing('https://sxlan.example/entrance')).toBeNull();
    });
});

describe('guardDevice', () => {
    it('401 wipes and reports revoked', async () => {
        vi.stubGlobal(
            'fetch',
            vi.fn(
                async () =>
                    new Response(
                        '{"message":"Unknown or revoked entrance device."}',
                        { status: 401 },
                    ),
            ),
        );
        const wipe = vi.fn(async () => undefined);
        const api = new EntranceApi('https://sxlan.example', TOKEN);

        // Derivation: unsynced scans in IndexedDB are lost by design when the
        // device is revoked; what must hold is that the wipe runs exactly
        // once and the caller is told, so the tablet shows "revoked".
        const outcome = await guardDevice(() => api.delta(0), wipe);

        expect(outcome).toEqual({ revoked: true });
        expect(wipe).toHaveBeenCalledTimes(1);
    });

    it('treats a 401 from any endpoint as a rejection', async () => {
        vi.stubGlobal(
            'fetch',
            vi.fn(async () => new Response('{}', { status: 401 })),
        );
        const api = new EntranceApi('https://sxlan.example', TOKEN);

        await expect(api.signingKeys()).rejects.toBeInstanceOf(
            DeviceRejectedError,
        );
        await expect(api.delta(0)).rejects.toBeInstanceOf(DeviceRejectedError);
        await expect(api.submitScans([])).rejects.toBeInstanceOf(
            DeviceRejectedError,
        );
    });

    it('does not wipe on a server error or a dead network, and rethrows', async () => {
        const wipe = vi.fn(async () => undefined);
        const api = new EntranceApi('https://sxlan.example', TOKEN);

        vi.stubGlobal(
            'fetch',
            vi.fn(async () => new Response('{}', { status: 500 })),
        );
        await expect(guardDevice(() => api.delta(0), wipe)).rejects.toThrow(
            'failed with 500',
        );

        vi.stubGlobal(
            'fetch',
            vi.fn(async () => Promise.reject(new TypeError('Failed to fetch'))),
        );
        await expect(guardDevice(() => api.delta(0), wipe)).rejects.toThrow(
            'Failed to fetch',
        );

        expect(wipe).not.toHaveBeenCalled();
    });

    it('returns the value when the work succeeds', async () => {
        const wipe = vi.fn(async () => undefined);

        expect(await guardDevice(async () => 42, wipe)).toEqual({
            revoked: false,
            value: 42,
        });
        expect(wipe).not.toHaveBeenCalled();
    });

    it('gives every request a timeout signal, so a hung POST cannot hold the flush', async () => {
        const fetcher = vi.fn(
            async () => new Response('{"results":[]}', { status: 200 }),
        );
        vi.stubGlobal('fetch', fetcher);

        await new EntranceApi('https://sxlan.example', TOKEN).submitScans([]);

        const init = (
            fetcher.mock.calls[0] as unknown as [string, RequestInit]
        )[1];
        expect(init.signal).toBeInstanceOf(AbortSignal);
    });

    it('sends the token as a bearer header', async () => {
        const fetcher = vi.fn(
            async () => new Response('{"keys":[]}', { status: 200 }),
        );
        vi.stubGlobal('fetch', fetcher);

        await new EntranceApi('https://sxlan.example', TOKEN).signingKeys();

        const init = (
            fetcher.mock.calls[0] as unknown as [string, RequestInit]
        )[1];
        expect((init.headers as Record<string, string>).Authorization).toBe(
            `Bearer ${TOKEN}`,
        );
    });
});

describe('wipeIfRejectedIsCurrent', () => {
    const NEWER = 'Zzz999Yyy888Xxx777Www666Vvv555Uuu444Ttt333Sss222';

    it('a 401 for the current token wipes', async () => {
        const wipe = vi.fn(async () => undefined);

        expect(
            await wipeIfRejectedIsCurrent(TOKEN, async () => TOKEN, wipe),
        ).toBe(true);
        expect(wipe).toHaveBeenCalledTimes(1);
    });

    it('a 401 for an older token does not wipe the newer pairing', async () => {
        const wipe = vi.fn(async () => undefined);

        // Derivation: another window paired NEWER after this instance sent TOKEN.
        expect(
            await wipeIfRejectedIsCurrent(TOKEN, async () => NEWER, wipe),
        ).toBe(false);
        expect(wipe).not.toHaveBeenCalled();
    });

    it('a 401 when nothing is stored any more does not wipe either', async () => {
        const wipe = vi.fn(async () => undefined);

        expect(
            await wipeIfRejectedIsCurrent(TOKEN, async () => null, wipe),
        ).toBe(false);
        expect(wipe).not.toHaveBeenCalled();
    });

    it('carries the rejected token from the request through guardDevice', async () => {
        vi.stubGlobal(
            'fetch',
            vi.fn(async () => new Response('{}', { status: 401 })),
        );
        const seen = vi.fn(async (token: string) => void token);

        await guardDevice(
            () => new EntranceApi('https://sxlan.example', TOKEN).delta(0),
            seen,
        );

        expect(seen).toHaveBeenCalledWith(TOKEN);
    });
});

describe('pairingTokenFromScan', () => {
    it('reads the token from the URL fragment of a pairing QR', () => {
        expect(
            pairingTokenFromScan(
                `https://sxlan.example/entrance#pair=${TOKEN}`,
            ),
        ).toBe(TOKEN);
    });

    it('refuses a ticket code, a URL without a fragment and plain text', () => {
        expect(pairingTokenFromScan('KVX1.kid.body.sig')).toBeNull();
        expect(
            pairingTokenFromScan('https://sxlan.example/entrance'),
        ).toBeNull();
        expect(pairingTokenFromScan('')).toBeNull();
    });
});

describe('revocationAction (a second 401 for the same revocation)', () => {
    it('handles the first rejection of the token this window holds', () => {
        expect(revocationAction('tok', 'tok', false)).toBe('handle');
    });

    it('joins a revocation already in flight instead of starting another', () => {
        expect(revocationAction('tok', 'tok', true)).toBe('join');
    });

    it('ignores a rejection of a token this window has already moved off', () => {
        // The first 401 wiped and reset the pairing screen (in-memory token
        // null); a late second 401 must not touch the "revoked" notice.
        expect(revocationAction('tok', null, false)).toBe('ignore');
        expect(revocationAction('old', 'new', false)).toBe('ignore');
        expect(revocationAction('tok', null, true)).toBe('ignore');
    });
});

describe('afterUnwiped', () => {
    it('keeps the revoked notice when nothing is stored any more', () => {
        expect(afterUnwiped(null)).toBe('keep-notice');
    });

    it('follows a newer pairing another window stored', () => {
        expect(afterUnwiped('newer')).toBe('follow-stored');
    });
});
