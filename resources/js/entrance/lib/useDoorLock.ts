import { computed, ref } from 'vue';
import {
    NO_ATTEMPTS,
    isAttempts,
    isLockConfig,
    lockSupported as realLockSupported,
    recordWrongTry,
    sameLock,
    verifyPin as realVerifyPin,
    waitRemainingMs,
} from './doorLock';
import type { Attempts, LockConfig } from './doorLock';
import { deleteState, getState, putState } from './store';
import type { DoorSession } from './useDoorSession';

/**
 * The door's PIN lock (#657): whether it is configured, whether it is locked,
 * the wrong-try wait, the idle timer. Everything is kept in the door's
 * IndexedDB `state` store, so a reload, a browser restart and the update
 * reload come back locked (D-LCK-05), and the wipe (revocation, "Reset
 * device") takes it all away because it clears every store (D-LCK-05).
 *
 * It registers with the session's hooks like the other composables and never
 * edits the session core: the config arrives with the delta (D-LCK-03),
 * "no lock" is `lock: null` there, and a door whose server is older than the
 * lock simply never sees the key and keeps what it has.
 *
 * When `crypto.subtle` is missing (a page that is not a secure context) a
 * configured PIN cannot be checked. The door then behaves as if it had no
 * lock at all and says so on the scan screen, rather than ever locking staff
 * out for good (D-LCK-04). Background sync is not touched by any of this.
 */

/** The parts of the outside world a test replaces. */
export type DoorLockEnv = {
    now: () => number;
    supported: () => boolean;
    verify: (pin: string, config: LockConfig) => Promise<boolean>;
};

export type LockSession = Pick<
    DoorSession,
    'generation' | 'onReset' | 'onHydrate' | 'onDelta'
>;

export type SubmitResult = 'ok' | 'wrong' | 'wait' | 'busy' | 'unavailable';

const KEY_CONFIG = 'lock_config';
const KEY_LOCKED = 'lock_locked';
const KEY_ATTEMPTS = 'lock_attempts';

/** Events that count as activity for the idle timer (a scan is reported with `touch()`). */
const ACTIVITY_EVENTS = ['pointerdown', 'keydown', 'touchstart'] as const;

export function useDoorLock(
    session: LockSession,
    env: Partial<DoorLockEnv> = {},
) {
    const now = env.now ?? (() => Date.now());
    const supported = env.supported ?? realLockSupported;
    const verify = env.verify ?? realVerifyPin;

    const config = ref<LockConfig | null>(null);
    const lockedRaw = ref(false);
    const attempts = ref<Attempts>({ ...NO_ATTEMPTS });
    /** Ticks once a second while locked, so the wait counts down. */
    const tick = ref(now());
    const checking = ref(false);
    let lastActivity = now();
    let idleTimer: number | undefined;

    /** A configured lock this door can actually check. */
    const active = computed(() => config.value !== null && supported());
    /** A PIN is configured but this page cannot check it (not a secure context). */
    const unavailable = computed(() => config.value !== null && !supported());
    const locked = computed(() => active.value && lockedRaw.value);
    /** The lock button is offered only where a lock exists and works. */
    const canLock = computed(() => active.value && !lockedRaw.value);
    const waitSeconds = computed(() =>
        Math.ceil(waitRemainingMs(attempts.value, tick.value) / 1000),
    );

    async function persist(key: string, value: unknown): Promise<void> {
        const gen = session.generation.current();

        try {
            await putState(key, value);

            // A wipe or re-pairing while the write was in flight: take it back.
            if (!session.generation.isCurrent(gen)) {
                await deleteState(key);
            }
        } catch (error) {
            // A write that fails must not turn a wrong try into a crash on
            // the lock screen; the state in memory still holds.
            console.error(error);
        }
    }

    async function forget(key: string): Promise<void> {
        await deleteState(key);
    }

    function clearMemory(): void {
        config.value = null;
        lockedRaw.value = false;
        attempts.value = { ...NO_ATTEMPTS };
    }

    /** Persisted `locked` without a usable lock is stale: drop it so it can never lock anyone out. */
    async function reconcile(): Promise<void> {
        if (!active.value && lockedRaw.value) {
            lockedRaw.value = false;
            await forget(KEY_LOCKED);
        }
    }

    session.onReset(clearMemory);

    session.onHydrate(async () => {
        const storedConfig = await getState<unknown>(KEY_CONFIG);
        const storedAttempts = await getState<unknown>(KEY_ATTEMPTS);

        config.value = isLockConfig(storedConfig) ? storedConfig : null;
        attempts.value = isAttempts(storedAttempts)
            ? storedAttempts
            : { ...NO_ATTEMPTS };
        lockedRaw.value = (await getState<unknown>(KEY_LOCKED)) === true;
        tick.value = now();
        lastActivity = now();

        await reconcile();
    });

    session.onDelta(async (delta, superseded) => {
        // A server older than the lock sends no key: keep what is stored.
        if (delta.lock === undefined) {
            return;
        }

        const next = isLockConfig(delta.lock) ? delta.lock : null;

        if (superseded()) {
            return;
        }

        if (next === null) {
            // The PIN was removed in the console: the door unlocks by itself
            // (D-LCK-07). A malformed config reads the same, never "locked".
            const had = config.value !== null || lockedRaw.value;

            clearMemory();

            if (had) {
                await Promise.all([
                    forget(KEY_CONFIG),
                    forget(KEY_LOCKED),
                    forget(KEY_ATTEMPTS),
                ]);
            }

            return;
        }

        if (sameLock(config.value, next)) {
            return;
        }

        const pinChanged =
            config.value === null ||
            config.value.hash !== next.hash ||
            config.value.salt !== next.salt;

        config.value = next;

        if (pinChanged) {
            // A new PIN starts with a clean slate of tries.
            attempts.value = { ...NO_ATTEMPTS };
            await forget(KEY_ATTEMPTS);
        }

        await persist(KEY_CONFIG, { ...next });
    });

    /** Locks the door (the button, or the idle timer). Nothing happens without a working lock. */
    async function lock(): Promise<void> {
        if (!canLock.value) {
            return;
        }

        lockedRaw.value = true;
        tick.value = now();
        await persist(KEY_LOCKED, true);
    }

    /**
     * Checks a PIN. A try during the wait is refused without being counted;
     * a wrong one is booked and persisted before the answer, so a reload does
     * not give the tries back (D-LCK-09).
     */
    async function submit(pin: string): Promise<SubmitResult> {
        const current = config.value;

        if (!locked.value || current === null) {
            return supported() ? 'ok' : 'unavailable';
        }

        if (checking.value) {
            return 'busy';
        }

        tick.value = now();

        if (waitRemainingMs(attempts.value, now()) > 0) {
            return 'wait';
        }

        checking.value = true;

        try {
            const correct = await verify(pin, current);

            // The PIN may have been replaced while this was being derived.
            if (config.value !== current) {
                return 'busy';
            }

            if (correct) {
                lockedRaw.value = false;
                attempts.value = { ...NO_ATTEMPTS };
                lastActivity = now();
                await Promise.all([forget(KEY_LOCKED), forget(KEY_ATTEMPTS)]);

                return 'ok';
            }

            attempts.value = recordWrongTry(attempts.value, now());
            tick.value = now();
            // A plain copy: IndexedDB cannot clone a reactive proxy.
            await persist(KEY_ATTEMPTS, { ...attempts.value });

            return waitRemainingMs(attempts.value, now()) > 0
                ? 'wait'
                : 'wrong';
        } finally {
            checking.value = false;
        }
    }

    /** Any touch, key or scan: the door is in use, so the idle timer starts over. */
    function touch(): void {
        lastActivity = now();
    }

    function checkIdle(): void {
        tick.value = now();

        const seconds = config.value?.idle_seconds ?? 0;

        if (
            canLock.value &&
            seconds > 0 &&
            now() - lastActivity >= seconds * 1000
        ) {
            void lock();
        }
    }

    function start(): void {
        for (const type of ACTIVITY_EVENTS) {
            document.addEventListener(type, touch, true);
        }

        window.clearInterval(idleTimer);
        idleTimer = window.setInterval(checkIdle, 1000);
    }

    function stop(): void {
        for (const type of ACTIVITY_EVENTS) {
            document.removeEventListener(type, touch, true);
        }

        window.clearInterval(idleTimer);
    }

    return {
        config,
        locked,
        canLock,
        unavailable,
        waitSeconds,
        checking,
        lock,
        submit,
        touch,
        checkIdle,
        start,
        stop,
    };
}

export type DoorLock = ReturnType<typeof useDoorLock>;
