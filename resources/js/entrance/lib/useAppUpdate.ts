import {
    computed,
    getCurrentScope,
    onScopeDispose,
    ref,
    shallowRef,
    watch,
} from 'vue';
import type { Ref } from 'vue';
import type { DoorSession } from './useDoorSession';

/**
 * The registration `entrance-client.ts` obtained by hand (scope /entrance).
 * Set once; `useAppUpdate` watches it, so the registration stays manual and
 * a failed registration simply leaves this `null` (no banner, no polling).
 */
export const swRegistration = shallowRef<ServiceWorkerRegistration | null>(
    null,
);

/** What the update banner needs of the session (a fake fits in tests). */
export type UpdateSession = Pick<DoorSession, 'pendingCount' | 'requestFlush'>;

export type UpdateAction = 'sync' | 'update';

/** The browser pieces, injectable for tests. */
export type UpdateEnvironment = {
    registration: Ref<ServiceWorkerRegistration | null>;
    container: Pick<
        ServiceWorkerContainer,
        'controller' | 'addEventListener' | 'removeEventListener'
    > | null;
    reload: () => void;
    isOnline: () => boolean;
    now: () => number;
};

export const UPDATE_CHECK_INTERVAL_MS = 30 * 60 * 1000;
export const VISIBILITY_CHECK_THROTTLE_MS = 5 * 60 * 1000;
/** If the new worker never takes over, let the operator try again. */
export const APPLY_TIMEOUT_MS = 10 * 1000;

function browserEnvironment(): UpdateEnvironment {
    return {
        registration: swRegistration,
        container:
            typeof navigator !== 'undefined' && 'serviceWorker' in navigator
                ? navigator.serviceWorker
                : null,
        reload: () => location.reload(),
        isOnline: () => navigator.onLine,
        now: () => Date.now(),
    };
}

/**
 * "New version available" state for the door client (patch 0.15.1).
 *
 * The service worker runs in prompt mode: a new build installs and then
 * waits; nothing reloads the page by itself, because a door tablet in the
 * middle of a queue must never lose the screen. The operator decides, and
 * `perform()` first saves unsynced scans ("sync first"), then asks the
 * waiting worker to take over (`SKIP_WAITING`) and reloads exactly once when
 * the controller has changed.
 *
 * A fresh start (power-cycle, new tab, every client closed) needs none of
 * this: the waiting worker activates by itself once no page of the scope is
 * open, so the next boot is on the new version.
 *
 * A tablet left open never navigates, so the browser's own update check
 * would not run: while online `registration.update()` runs every 30 minutes
 * and when the page becomes visible again (at most every 5 minutes).
 */
export function useAppUpdate(
    session: UpdateSession,
    environment: Partial<UpdateEnvironment> = {},
) {
    const env = { ...browserEnvironment(), ...environment };
    const waiting = shallowRef<ServiceWorker | null>(null);
    const applying = ref(false);
    const syncing = ref(false);
    let reloaded = false;
    let lastCheck = env.now();
    let applyTimer: ReturnType<typeof setTimeout> | null = null;
    const cleanups: Array<() => void> = [];

    const updateAvailable = computed(() => waiting.value !== null);
    const action = computed<UpdateAction>(() =>
        session.pendingCount.value > 0 ? 'sync' : 'update',
    );

    function watchInstalling(worker: ServiceWorker): void {
        const onChange = (): void => {
            if (worker.state === 'installed' && env.container?.controller) {
                // With no controller this is the first install: the worker
                // activates by itself and there is nothing to update from.
                waiting.value = worker;
            } else if (
                worker.state === 'redundant' ||
                worker.state === 'activated'
            ) {
                if (waiting.value === worker) {
                    waiting.value = null;
                }
            }
        };

        worker.addEventListener('statechange', onChange);
        cleanups.push(() =>
            worker.removeEventListener('statechange', onChange),
        );
        onChange();
    }

    function track(registration: ServiceWorkerRegistration): void {
        if (registration.waiting) {
            watchInstalling(registration.waiting);
            waiting.value = registration.waiting;
        }

        const onUpdateFound = (): void => {
            if (registration.installing) {
                watchInstalling(registration.installing);
            }
        };

        registration.addEventListener('updatefound', onUpdateFound);
        cleanups.push(() =>
            registration.removeEventListener('updatefound', onUpdateFound),
        );

        // An update may already be installing when we start listening.
        onUpdateFound();
    }

    function checkForUpdate(): void {
        const registration = env.registration.value;

        if (registration === null || !env.isOnline()) {
            return;
        }

        lastCheck = env.now();
        void Promise.resolve(registration.update()).catch(() => {
            // A failed check is retried at the next tick; never surfaced.
        });
    }

    function onVisibility(): void {
        if (
            document.visibilityState === 'visible' &&
            env.now() - lastCheck >= VISIBILITY_CHECK_THROTTLE_MS
        ) {
            checkForUpdate();
        }
    }

    function applyUpdate(): void {
        const worker = waiting.value;

        if (worker === null || applying.value || env.container === null) {
            return;
        }

        const container = env.container;
        applying.value = true;

        const onControllerChange = (): void => {
            container.removeEventListener(
                'controllerchange',
                onControllerChange,
            );

            // One reload per apply; a second controllerchange (another tab
            // updating too) must not loop the page.
            if (!reloaded) {
                reloaded = true;
                env.reload();
            }
        };

        container.addEventListener('controllerchange', onControllerChange);
        applyTimer = setTimeout(() => {
            container.removeEventListener(
                'controllerchange',
                onControllerChange,
            );
            applying.value = false;
        }, APPLY_TIMEOUT_MS);
        worker.postMessage({ type: 'SKIP_WAITING' });
    }

    /** The banner button: save unsynced scans first, then update. */
    async function perform(): Promise<void> {
        if (applying.value || syncing.value) {
            return;
        }

        if (action.value === 'sync') {
            syncing.value = true;

            try {
                await session.requestFlush();
            } catch {
                // The count stays, and with it the "sync first" label.
            } finally {
                syncing.value = false;
            }

            return;
        }

        applyUpdate();
    }

    const stopWatching = watch(
        env.registration,
        (registration) => {
            if (registration !== null) {
                track(registration);
            }
        },
        { immediate: true },
    );

    const interval = setInterval(checkForUpdate, UPDATE_CHECK_INTERVAL_MS);

    if (typeof document !== 'undefined') {
        document.addEventListener('visibilitychange', onVisibility);
    }

    function dispose(): void {
        stopWatching();
        clearInterval(interval);

        if (applyTimer !== null) {
            clearTimeout(applyTimer);
        }

        if (typeof document !== 'undefined') {
            document.removeEventListener('visibilitychange', onVisibility);
        }

        cleanups.splice(0).forEach((cleanup) => cleanup());
    }

    if (getCurrentScope()) {
        onScopeDispose(dispose);
    }

    return {
        updateAvailable,
        action,
        applying,
        syncing,
        perform,
        checkForUpdate,
        dispose,
    };
}
