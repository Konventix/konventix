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

import { usePushSubscription } from './usePushSubscription';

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
});
