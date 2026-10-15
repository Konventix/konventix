import { ed25519 } from '@noble/curves/ed25519.js';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { effectScope } from 'vue';
import { REJECTION, evaluateScan } from './evaluate';
import type { DeltaResponse } from './sync';
import type { SigningKey } from './token';
import { useDoorSession } from './useDoorSession';

/**
 * #24: a storno reaches the door through the delta feed, not through a new
 * token. The ticket the guest holds is unchanged and verifies; what rejects
 * it is the `revoked` entry the server wrote when the registration was
 * cancelled (`EntranceDeltaEntry::KIND_REVOKED`). These tests pin the client
 * half of that: a token cached offline is accepted until the delta says
 * otherwise, and the revocation survives a reload from the stored entries.
 */

const store = vi.hoisted(() => ({
    entries: new Map<string, { admission_id: string; kind: string }>(),
    state: new Map<string, unknown>(),
}));

vi.mock('./store', async (importOriginal) => ({
    ...(await importOriginal<Record<string, unknown>>()),
    wipeAll: vi.fn(async () => {
        store.entries.clear();
        store.state.clear();
    }),
    setDeviceToken: vi.fn(async () => undefined),
    getState: vi.fn(async (key: string) => store.state.get(key)),
    putState: vi.fn(async (key: string, value: unknown) => {
        store.state.set(key, value);

        return key;
    }),
    deleteState: vi.fn(async (key: string) => void store.state.delete(key)),
    allDeltaEntries: vi.fn(async () => [...store.entries.values()]),
    putDeltaEntry: vi.fn(
        async (entry: { admission_id: string; kind: string }) => {
            store.entries.set(entry.admission_id, entry);
        },
    ),
    deleteDeltaEntryIfKind: vi.fn(async () => undefined),
    allConditions: vi.fn(async () => []),
    putConditions: vi.fn(async () => undefined),
}));

vi.mock('./queue', async (importOriginal) => ({
    ...(await importOriginal<Record<string, unknown>>()),
    pendingItems: vi.fn(async () => []),
}));

afterEach(() => {
    store.entries.clear();
    store.state.clear();
    vi.unstubAllGlobals();
});

const AT = new Date('2026-08-12T12:00:00');

function base64(bytes: Uint8Array): string {
    return btoa(String.fromCharCode(...bytes));
}

function base64Url(input: string): string {
    return input.replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
}

function mintToken(admissionId: string): { token: string; key: SigningKey } {
    const kid = 'testkid';
    const secret = ed25519.utils.randomSecretKey();
    const body = base64Url(
        btoa(
            JSON.stringify({
                tid: admissionId,
                evt: 'evt',
                nonce: 'n1',
                iat: 1_700_000_000,
                exp: 4_100_000_000,
                days: [],
            }),
        ),
    );
    const signature = ed25519.sign(
        new TextEncoder().encode(`KVX1.${kid}.${body}`),
        secret,
    );

    return {
        token: `KVX1.${kid}.${body}.${base64Url(base64(signature))}`,
        key: {
            kid,
            alg: 'Ed25519',
            public_key: base64(ed25519.getPublicKey(secret)),
            expires_at: '2030-01-01T00:00:00+00:00',
        },
    };
}

function deltaBody(
    entries: DeltaResponse['entries'],
    next: number,
): DeltaResponse {
    return {
        since: 0,
        next,
        entries,
        event: { id: 'evt', name: 'Event', timezone: 'UTC' },
        checkpoint: { id: 'cp', name: 'Gate' },
        device: { label: 'Door 1', expires_at: null },
        reentry_policy: 'unlimited',
        days: [],
        poll_seconds: 30,
        stale_after_seconds: 900,
    };
}

/** Answers the two sync calls from the given keys and the next delta body. */
function serveFeed(key: SigningKey, delta: DeltaResponse): void {
    vi.stubGlobal(
        'fetch',
        vi.fn(async (url: string) => ({
            status: 200,
            ok: true,
            json: async () =>
                url.includes('/signing-keys') ? { keys: [key] } : delta,
        })),
    );
}

function newSession() {
    const scope = effectScope();
    const session = scope.run(() =>
        useDoorSession({
            getDeviceToken: async () => 'tok',
            origin: () => 'http://localhost',
        }),
    )!;

    return { session, scope };
}

describe('useDoorSession revoked admissions (#24)', () => {
    it('rejects an offline-cached token once a delta carries its revocation, and still does after a reload', async () => {
        vi.stubGlobal('window', {
            location: { hash: '', pathname: '/', search: '' },
            history: { replaceState: vi.fn() },
            setInterval: vi.fn(),
            clearInterval: vi.fn(),
            addEventListener: vi.fn(),
            removeEventListener: vi.fn(),
        });

        const { token, key } = mintToken('01REFUNDED');
        const { session, scope } = newSession();
        session.deviceToken.value = 'tok';

        // First sync: the feed knows nothing against this ticket, so the
        // token the guest saved on their phone is good at the door.
        serveFeed(key, deltaBody([], 1));
        await session.runSync();

        expect(evaluateScan(token, session.localState(), AT)).toMatchObject({
            accepted: true,
            admissionId: '01REFUNDED',
        });

        // The order is refunded; the next delta carries the revocation.
        serveFeed(
            key,
            deltaBody([{ admission_id: '01REFUNDED', kind: 'revoked' }], 2),
        );
        await session.runSync();

        expect(session.revoked.value.has('01REFUNDED')).toBe(true);
        expect(evaluateScan(token, session.localState(), AT)).toMatchObject({
            accepted: false,
            reason: REJECTION.AdmissionNotValid,
        });

        scope.stop();

        // A reload (or a restart of the door app) with no uplink: the
        // revocation is rebuilt from the stored delta entries alone.
        vi.stubGlobal(
            'fetch',
            vi.fn(async () => {
                throw new Error('offline');
            }),
        );
        vi.spyOn(console, 'error').mockImplementation(() => {});

        const reloaded = newSession();
        await reloaded.session.hydrate();

        expect(reloaded.session.revoked.value.has('01REFUNDED')).toBe(true);
        expect(
            evaluateScan(token, reloaded.session.localState(), AT),
        ).toMatchObject({
            accepted: false,
            reason: REJECTION.AdmissionNotValid,
        });

        reloaded.scope.stop();
    });
});
