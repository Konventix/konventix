import { trans } from 'laravel-vue-i18n';
import { onMounted, ref } from 'vue';
import {
    destroy as pushDestroy,
    store as pushStore,
} from '@/routes/push-subscriptions';

/**
 * Push on this device (ADR-0041 point 7): the subscription lives in the
 * browser's push manager; the backend only mirrors it. `push-sw.js` is a
 * static worker that renders the typed payload — nothing else.
 *
 * Shared by the settings page and the prompt banner (#433), so both ask the
 * same way and report failures the same way.
 *
 * The permission is the browser's, and it is asked for exactly once (#294):
 * after `denied` no call to `requestPermission()` ever prompts again — the
 * person has to allow the site in the browser's own settings. So callers say
 * how, follow that change live through the Permissions API instead of
 * demanding a reload, and tell the difference between "declined" and
 * "closed the prompt without answering" (`default` stays `default`).
 */
export function browserSupportsPush(): boolean {
    return (
        typeof window !== 'undefined' &&
        'serviceWorker' in navigator &&
        'PushManager' in window &&
        'Notification' in window
    );
}

/**
 * Returns a `Uint8Array<ArrayBuffer>` rather than the `ArrayBufferLike` that
 * `Uint8Array.from` infers: `applicationServerKey` takes a `BufferSource`, and
 * a shared-memory-backed view is not one.
 */
export function urlBase64ToUint8Array(base64: string): Uint8Array<ArrayBuffer> {
    const padding = '='.repeat((4 - (base64.length % 4)) % 4);
    const raw = window.atob(
        (base64 + padding).replace(/-/g, '+').replace(/_/g, '/'),
    );
    const bytes = new Uint8Array(new ArrayBuffer(raw.length));

    for (let index = 0; index < raw.length; index += 1) {
        bytes[index] = raw.charCodeAt(index);
    }

    return bytes;
}

async function pushRequest(
    url: string,
    method: 'POST' | 'DELETE',
    body: Record<string, unknown>,
): Promise<void> {
    const xsrf = document.cookie
        .split('; ')
        .find((row) => row.startsWith('XSRF-TOKEN='))
        ?.split('=')[1];

    const response = await fetch(url, {
        method,
        headers: {
            Accept: 'application/json',
            'Content-Type': 'application/json',
            'X-Requested-With': 'XMLHttpRequest',
            ...(xsrf ? { 'X-XSRF-TOKEN': decodeURIComponent(xsrf) } : {}),
        },
        credentials: 'same-origin',
        body: JSON.stringify(body),
    });

    if (!response.ok) {
        throw new Error(`Push subscription request failed: ${response.status}`);
    }
}

/**
 * What this machine looks like beyond its user agent (#485): Chrome sends
 * the same agent on every machine with the same OS and version, and the
 * backend groups one browser's origins by agent plus this hint. Values that
 * are the same on every origin of one browser — not the zoom level, which is
 * per site. The screen's sides are sorted so a rotated phone stays one
 * device. The backend stores only a hash.
 */
export function deviceHint(): string {
    const sides = [window.screen.width, window.screen.height].sort(
        (a, b) => a - b,
    );

    return [
        sides.join('x'),
        navigator.hardwareConcurrency ?? '',
        Intl.DateTimeFormat().resolvedOptions().timeZone,
        navigator.language,
    ].join('|');
}

async function storeSubscription(
    subscription: PushSubscription,
): Promise<void> {
    const json = subscription.toJSON();
    await pushRequest(pushStore().url, 'POST', {
        endpoint: json.endpoint,
        p256dh: json.keys?.p256dh,
        auth: json.keys?.auth,
        device: deviceHint(),
    });
}

const SYNCED_KEY = 'konventix.push.synced';

/**
 * Re-registers a live subscription once per browser session (#485). The
 * backend keeps the host, brand and browser each endpoint was made on, and
 * rows from before it did know none of them; the store is idempotent per
 * endpoint, so this also refreshes rotated keys. Quiet on failure: nothing
 * the person did is at stake, and the next session tries again.
 */
async function syncOnce(subscription: PushSubscription): Promise<void> {
    try {
        // Keyed by endpoint: a subscription renewed in this session is a
        // new endpoint and gets registered too.
        // Keyed by endpoint: a subscription renewed in this session is a
        // new endpoint and gets registered too.
        if (
            window.sessionStorage.getItem(SYNCED_KEY) === subscription.endpoint
        ) {
            return;
        }

        await storeSubscription(subscription);
        window.sessionStorage.setItem(SYNCED_KEY, subscription.endpoint);
    } catch (failure) {
        console.warn(failure);
    }
}

function reasonOf(failure: unknown): string {
    return failure instanceof Error && failure.message !== ''
        ? failure.message
        : String(failure);
}

export function usePushSubscription() {
    const supported = browserSupportsPush();
    const permission = ref<NotificationPermission>('default');
    const enabled = ref(false);
    const busy = ref(false);
    const promptDismissed = ref(false);
    // A failed subscribe or request is told to the person (#433): before, the
    // `finally` swallowed the click into silence.
    const error = ref<string | null>(null);

    async function refresh(): Promise<void> {
        if (!supported) {
            return;
        }

        permission.value = Notification.permission;

        const registration =
            await navigator.serviceWorker.getRegistration('/push-sw.js');
        const subscription = await registration?.pushManager.getSubscription();
        enabled.value = !!subscription;

        if (subscription && permission.value === 'granted') {
            await syncOnce(subscription);
        }
    }

    onMounted(async () => {
        if (!supported) {
            return;
        }

        await refresh();

        // Follow the browser's site settings live: someone who unblocks the
        // site in the address bar's permission panel comes back to a page
        // that already offers the button. Safari does not know the
        // `notifications` permission name and throws — then a manual check
        // is the way back.
        try {
            const status = await navigator.permissions.query({
                name: 'notifications',
            });
            status.addEventListener('change', () => {
                void refresh();
            });
        } catch {
            // No live updates on this browser; the manual check remains.
        }
    });

    /**
     * Asks for the permission only when it is still undecided; `granted`
     * skips the prompt, `denied` is an answer, not an error. Must be called
     * from the click itself, with nothing awaited before it — browsers refuse
     * a prompt that is not the direct result of a user gesture.
     */
    async function enable(publicKey: string): Promise<void> {
        busy.value = true;
        promptDismissed.value = false;
        error.value = null;

        try {
            if (Notification.permission !== 'granted') {
                const answer = await Notification.requestPermission();
                permission.value = answer;

                if (answer !== 'granted') {
                    promptDismissed.value = answer === 'default';

                    return;
                }
            }

            const registration =
                await navigator.serviceWorker.register('/push-sw.js');
            const subscription = await registration.pushManager.subscribe({
                userVisibleOnly: true,
                applicationServerKey: urlBase64ToUint8Array(publicKey),
            });

            await storeSubscription(subscription);

            enabled.value = true;
        } catch (failure) {
            console.error(failure);
            error.value = trans(
                'Notifications could not be turned on on this device: :reason',
                { reason: reasonOf(failure) },
            );
        } finally {
            busy.value = false;
        }
    }

    async function disable(): Promise<void> {
        busy.value = true;
        error.value = null;

        try {
            const registration =
                await navigator.serviceWorker.getRegistration('/push-sw.js');
            const subscription =
                await registration?.pushManager.getSubscription();

            if (subscription) {
                await pushRequest(pushDestroy().url, 'DELETE', {
                    endpoint: subscription.endpoint,
                });
                await subscription.unsubscribe();
            }

            enabled.value = false;
        } catch (failure) {
            console.error(failure);
            error.value = trans(
                'Notifications could not be turned off on this device: :reason',
                { reason: reasonOf(failure) },
            );
        } finally {
            busy.value = false;
        }
    }

    return {
        supported,
        permission,
        enabled,
        busy,
        promptDismissed,
        error,
        refresh,
        enable,
        disable,
    };
}
