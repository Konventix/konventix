import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { effectScope } from 'vue';
import vectors from '../../../../app-modules/admission/tests/fixtures/door-lock-vector.json';
import { MAX_TRIES, WAIT_MS } from './doorLock';
import type { LockConfig } from './doorLock';
import type { DeltaResponse } from './sync';
import { useDoorLock } from './useDoorLock';
import { useDoorSession } from './useDoorSession';

/**
 * The door's PIN lock (#657) against the real session: the lock registers
 * with its hooks, the delta carries the config, the store is an in-memory
 * stand-in whose "wipe" empties it like `wipeAll()` empties IndexedDB.
 */
const store = vi.hoisted(() => ({
    state: new Map<string, unknown>(),
}));

vi.mock('./store', async (importOriginal) => ({
    ...(await importOriginal<Record<string, unknown>>()),
    wipeAll: vi.fn(async () => store.state.clear()),
    setDeviceToken: vi.fn(async () => undefined),
    getState: vi.fn(async (key: string) => store.state.get(key)),
    putState: vi.fn(async (key: string, value: unknown) => {
        // IndexedDB clones what it stores; a reactive proxy would throw here too.
        store.state.set(key, structuredClone(value));

        return key;
    }),
    deleteState: vi.fn(async (key: string) => void store.state.delete(key)),
    allDeltaEntries: vi.fn(async () => []),
    deleteDeltaEntryIfKind: vi.fn(async () => undefined),
    putDeltaEntry: vi.fn(async () => undefined),
    allConditions: vi.fn(async () => []),
    putConditions: vi.fn(async () => undefined),
}));

vi.mock('./queue', async (importOriginal) => ({
    ...(await importOriginal<Record<string, unknown>>()),
    pendingItems: vi.fn(async () => []),
}));

const PIN = vectors.vectors[0].pin;

function lockConfig(over: Partial<LockConfig> = {}): LockConfig {
    const v = vectors.vectors[0];

    return {
        salt: v.salt,
        iterations: v.iterations,
        hash: v.hash,
        idle_seconds: 300,
        ...over,
    };
}

function delta(lock: LockConfig | null | undefined): DeltaResponse {
    return {
        since: 0,
        next: 1,
        entries: [],
        event: { id: 'evt', name: 'Event', timezone: 'UTC' },
        checkpoint: { id: 'cp', name: 'Gate' },
        device: { label: 'Door 1', expires_at: null },
        reentry_policy: 'unlimited',
        days: [],
        poll_seconds: 30,
        stale_after_seconds: 900,
        ...(lock === undefined ? {} : { lock }),
    };
}

function serve(body: DeltaResponse): void {
    vi.stubGlobal(
        'fetch',
        vi.fn(async (url: string) => ({
            status: 200,
            ok: true,
            json: async () =>
                url.includes('/signing-keys') ? { keys: [] } : body,
        })),
    );
}

let clock = 1_000_000;
const now = () => clock;

function boot(env: Parameters<typeof useDoorLock>[1] = {}) {
    const scope = effectScope();
    const made = scope.run(() => {
        const session = useDoorSession({
            getDeviceToken: async () => 'tok',
            origin: () => 'http://localhost',
        });
        const lock = useDoorLock(session, { now, ...env });

        return { session, lock };
    })!;

    made.session.deviceToken.value = 'tok';

    return { ...made, scope };
}

beforeEach(() => {
    store.state.clear();
    clock = 1_000_000;
    vi.stubGlobal('window', {
        location: { hash: '', pathname: '/', search: '' },
        history: { replaceState: vi.fn() },
        setInterval: vi.fn(),
        clearInterval: vi.fn(),
        addEventListener: vi.fn(),
        removeEventListener: vi.fn(),
    });
});

afterEach(() => {
    vi.unstubAllGlobals();
});

describe('a door without a PIN', () => {
    it('has no lock button, never locks, even when idle for a day', async () => {
        const { session, lock } = boot();

        serve(delta(null));
        await session.runSync();
        clock += 24 * 3600 * 1000;
        lock.checkIdle();
        await lock.lock();

        expect(lock.canLock.value).toBe(false);
        expect(lock.locked.value).toBe(false);
    });

    it('keeps what it has when an older server sends no lock key', async () => {
        const { session, lock } = boot();

        serve(delta(lockConfig()));
        await session.runSync();
        serve(delta(undefined));
        await session.runSync();

        expect(lock.config.value).toEqual(lockConfig());
    });
});

describe('a door with a PIN', () => {
    async function configured() {
        const booted = boot();

        serve(delta(lockConfig()));
        await booted.session.runSync();

        return booted;
    }

    it('offers the lock button and locks with it', async () => {
        const { lock } = await configured();

        expect(lock.canLock.value).toBe(true);

        await lock.lock();

        expect(lock.locked.value).toBe(true);
        expect(lock.canLock.value).toBe(false);
        expect(store.state.get('lock_locked')).toBe(true);
    });

    it('locks by itself after the idle time, and a touch or a scan starts it over', async () => {
        const { lock } = await configured();
        lock.touch();

        clock += 299_000;
        lock.checkIdle();
        expect(lock.locked.value).toBe(false);

        // A touch (or a scan, which calls the same) restarts the 300 s.
        lock.touch();
        clock += 299_000;
        lock.checkIdle();
        expect(lock.locked.value).toBe(false);

        clock += 1_000;
        lock.checkIdle();
        expect(lock.locked.value).toBe(true);
    });

    it('never locks by itself when the idle time is off', async () => {
        const booted = boot();
        serve(delta(lockConfig({ idle_seconds: 0 })));
        await booted.session.runSync();

        clock += 10 * 3600 * 1000;
        booted.lock.checkIdle();

        expect(booted.lock.locked.value).toBe(false);
        expect(booted.lock.canLock.value).toBe(true);
    });

    it('unlocks with the right PIN and refuses a wrong one', async () => {
        const { lock } = await configured();
        await lock.lock();

        expect(await lock.submit('000000')).toBe('wrong');
        expect(lock.locked.value).toBe(true);

        expect(await lock.submit(PIN)).toBe('ok');
        expect(lock.locked.value).toBe(false);
        expect(store.state.has('lock_locked')).toBe(false);
    });

    it('waits 30 seconds after five wrong tries, even with the right PIN, and counts down', async () => {
        const { lock } = await configured();
        await lock.lock();

        for (let i = 1; i < MAX_TRIES; i += 1) {
            expect(await lock.submit('000000')).toBe('wrong');
        }

        expect(await lock.submit('000000')).toBe('wait');
        expect(lock.waitSeconds.value).toBe(30);
        // During the wait the right PIN is refused, and is not counted.
        expect(await lock.submit(PIN)).toBe('wait');
        expect(lock.locked.value).toBe(true);

        clock += WAIT_MS - 1_000;
        lock.checkIdle();
        expect(lock.waitSeconds.value).toBe(1);

        clock += 1_000;
        lock.checkIdle();
        expect(lock.waitSeconds.value).toBe(0);
        expect(await lock.submit(PIN)).toBe('ok');
    });

    it('comes back locked and with the wait still running after a reload', async () => {
        const first = await configured();
        await first.lock.lock();

        for (let i = 0; i < MAX_TRIES; i += 1) {
            await first.lock.submit('000000');
        }

        first.scope.stop();

        // A reload while offline: everything from the store alone.
        const reloaded = boot();
        await reloaded.session.hydrate();

        expect(reloaded.lock.locked.value).toBe(true);
        expect(reloaded.lock.waitSeconds.value).toBe(30);
        expect(await reloaded.lock.submit(PIN)).toBe('wait');

        clock += WAIT_MS;
        expect(await reloaded.lock.submit(PIN)).toBe('ok');

        // And once unlocked, a further reload stays unlocked.
        const again = boot();
        await again.session.hydrate();
        expect(again.lock.locked.value).toBe(false);
    });

    it('unlocks by itself when the PIN is removed in the console', async () => {
        const { session, lock } = await configured();
        await lock.lock();

        serve(delta(null));
        await session.runSync();

        expect(lock.locked.value).toBe(false);
        expect(lock.config.value).toBeNull();
        expect(store.state.has('lock_locked')).toBe(false);
        expect(store.state.has('lock_config')).toBe(false);
    });

    it('applies a changed PIN from then on, and stays locked until the new one', async () => {
        const { session, lock } = await configured();
        await lock.lock();

        const other = vectors.vectors[1];
        serve(
            delta(
                lockConfig({
                    salt: other.salt,
                    iterations: other.iterations,
                    hash: other.hash,
                }),
            ),
        );
        await session.runSync();

        expect(lock.locked.value).toBe(true);
        expect(await lock.submit(PIN)).toBe('wrong');
        expect(await lock.submit(other.pin)).toBe('ok');
    });

    it('keeps the old PIN while offline', async () => {
        const { session, lock } = await configured();
        await lock.lock();

        vi.stubGlobal(
            'fetch',
            vi.fn(async () => {
                throw new Error('offline');
            }),
        );
        await session.runSync();

        expect(await lock.submit(PIN)).toBe('ok');
    });

    it('keeps syncing while locked: a locked door still takes the feed', async () => {
        const { session, lock } = await configured();
        await lock.lock();

        serve({ ...delta(lockConfig()), next: 42 });
        await session.runSync();

        expect(session.cursor.value).toBe(42);
        expect(lock.locked.value).toBe(true);
    });

    it('is wiped with the device: no config, no locked state, and no lock on the pairing screen', async () => {
        const { session, lock } = await configured();
        await lock.lock();

        await session.resetDevice();

        expect(lock.config.value).toBeNull();
        expect(lock.locked.value).toBe(false);
        expect(store.state.size).toBe(0);

        // A device paired afresh starts unlocked.
        const fresh = boot();
        await fresh.session.hydrate();
        expect(fresh.lock.locked.value).toBe(false);
    });

    it('drops a stale locked flag that has no config, so it can never lock anyone in', async () => {
        store.state.set('lock_locked', true);

        const { session, lock } = boot();
        await session.hydrate();

        expect(lock.locked.value).toBe(false);
        expect(store.state.has('lock_locked')).toBe(false);
    });

    it('treats a malformed config in the feed as no lock', async () => {
        const { session, lock } = await configured();
        await lock.lock();

        serve(delta({ salt: 'zz', iterations: 0 } as unknown as LockConfig));
        await session.runSync();

        expect(lock.locked.value).toBe(false);
        expect(lock.config.value).toBeNull();
    });
});

describe('a page without crypto.subtle (not a secure context)', () => {
    it('behaves as if there were no lock, so staff cannot be locked out for good, and says so', async () => {
        const { session, lock } = boot({ supported: () => false });

        serve(delta(lockConfig()));
        await session.runSync();

        expect(lock.unavailable.value).toBe(true);
        expect(lock.canLock.value).toBe(false);

        await lock.lock();
        clock += 3600 * 1000;
        lock.checkIdle();

        expect(lock.locked.value).toBe(false);
    });

    it('unlocks a door that was locked before the page lost crypto', async () => {
        store.state.set('lock_config', lockConfig());
        store.state.set('lock_locked', true);

        const { session, lock } = boot({ supported: () => false });
        await session.hydrate();

        expect(lock.locked.value).toBe(false);
        expect(store.state.has('lock_locked')).toBe(false);
    });
});
