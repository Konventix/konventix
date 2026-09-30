type WakeLockSentinelLike = {
    release(): Promise<void>;
    addEventListener?(type: 'release', listener: () => void): void;
};
type WakeLockNavigator = {
    wakeLock?: { request(type: 'screen'): Promise<WakeLockSentinelLike> };
};

export type ScreenLock = {
    acquire(): Promise<boolean>;
    release(): Promise<void>;
};

/**
 * Keeps the door tablet awake while the scan screen is visible (spec §6.3).
 * The browser drops the lock itself when the tab is hidden (the sentinel
 * fires `release`, which clears our handle so the next acquire() requests
 * a fresh one); `keepAwakeWhileVisible` re-acquires on `visibilitychange`.
 * Never throws: a device without the API still scans, it just dims.
 */
export function keepAwake(
    nav: WakeLockNavigator = navigator as WakeLockNavigator,
): ScreenLock {
    let sentinel: WakeLockSentinelLike | null = null;
    let pending: Promise<boolean> | null = null;
    let wanted = false;

    async function request(): Promise<boolean> {
        try {
            const acquired = (await nav.wakeLock?.request('screen')) ?? null;

            if (acquired !== null && !wanted) {
                // Released while the request was pending: do not keep the lock.
                await acquired.release().catch(() => undefined);

                return false;
            }

            acquired?.addEventListener?.('release', () => {
                if (sentinel === acquired) {
                    sentinel = null;
                }
            });
            sentinel = acquired;
        } catch {
            sentinel = null;
        }

        return sentinel !== null;
    }

    return {
        acquire(): Promise<boolean> {
            wanted = true;

            if (sentinel !== null) {
                return Promise.resolve(true);
            }

            pending ??= request().finally(() => {
                pending = null;
            });

            return pending;
        },
        async release(): Promise<void> {
            const held = sentinel;

            wanted = false;
            sentinel = null;

            try {
                await held?.release();
            } catch {
                // Already released by the browser.
            }
        },
    };
}

type VisibilityTarget = Pick<
    Document,
    'addEventListener' | 'removeEventListener' | 'visibilityState'
>;

/**
 * Holds the lock while the scan screen is mounted: acquires now and again
 * whenever the page turns visible. Returns the cleanup (releases the lock).
 */
export function keepAwakeWhileVisible(
    lock: ScreenLock,
    doc: VisibilityTarget = document,
): () => void {
    const onChange = () => {
        if (doc.visibilityState === 'visible') {
            void lock.acquire();
        }
    };

    doc.addEventListener('visibilitychange', onChange);
    void lock.acquire();

    return () => {
        doc.removeEventListener('visibilitychange', onChange);
        void lock.release();
    };
}
