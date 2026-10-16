// @vitest-environment jsdom
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

vi.mock('laravel-vue-i18n', () => ({
    trans: (key: string, replace?: Record<string, string>) =>
        key.replace(':reason', replace?.reason ?? ''),
}));
vi.mock('@/routes/push-subscriptions', () => ({
    store: () => ({ url: '/push-subscriptions' }),
    destroy: () => ({ url: '/push-subscriptions' }),
}));

import { deviceHint, usePushSubscription } from './usePushSubscription';

const key = 'BAUDQkVHSUo';

describe('usePushSubscription', () => {
    beforeEach(() => {
        vi.spyOn(console, 'error').mockImplementation(() => {});
        vi.stubGlobal('PushManager', class {});
        vi.stubGlobal('Notification', {
            permission: 'granted',
            requestPermission: vi.fn(),
        });
    });

    afterEach(() => {
        vi.unstubAllGlobals();
        vi.restoreAllMocks();
    });

    function stubServiceWorker(subscribe: () => Promise<unknown>) {
        Object.defineProperty(navigator, 'serviceWorker', {
            configurable: true,
            value: {
                register: async () => ({ pushManager: { subscribe } }),
                getRegistration: async () => undefined,
            },
        });
    }

    it('sets a readable error when subscribe rejects', async () => {
        stubServiceWorker(() => Promise.reject(new Error('push service down')));
        const push = usePushSubscription();

        await push.enable(key);

        expect(push.error.value).toBe(
            'Notifications could not be turned on on this device: push service down',
        );
        expect(push.enabled.value).toBe(false);
        expect(push.busy.value).toBe(false);
    });

    it('does not treat a denied answer as an error', async () => {
        stubServiceWorker(() => Promise.reject(new Error('unused')));
        vi.stubGlobal('Notification', {
            permission: 'default',
            requestPermission: vi.fn(async () => 'denied'),
        });
        const push = usePushSubscription();

        await push.enable(key);

        expect(push.error.value).toBeNull();
        expect(push.permission.value).toBe('denied');
    });

    it('re-registers a live subscription once per session (#485)', async () => {
        window.sessionStorage.clear();
        const subscription = {
            endpoint: 'https://push.example.test/abc',
            toJSON: () => ({
                endpoint: 'https://push.example.test/abc',
                keys: { p256dh: 'p', auth: 'a' },
            }),
        };
        Object.defineProperty(navigator, 'serviceWorker', {
            configurable: true,
            value: {
                getRegistration: async () => ({
                    pushManager: { getSubscription: async () => subscription },
                }),
            },
        });
        const fetchMock = vi.fn<typeof fetch>(
            async () => new Response('{}', { status: 201 }),
        );
        vi.stubGlobal('fetch', fetchMock);
        const push = usePushSubscription();

        await push.refresh();
        await push.refresh();

        expect(push.enabled.value).toBe(true);
        expect(fetchMock).toHaveBeenCalledTimes(1);
        expect(JSON.parse(String(fetchMock.mock.calls[0]?.[1]?.body))).toEqual({
            endpoint: 'https://push.example.test/abc',
            p256dh: 'p',
            auth: 'a',
            device: deviceHint(),
        });
    });
});
