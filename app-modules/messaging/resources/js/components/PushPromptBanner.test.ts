// @vitest-environment jsdom
import { flushPromises, mount } from '@vue/test-utils';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { ref } from 'vue';

/**
 * The banner's visibility rules and its click path (#433), against a
 * browser stub: the interesting part is what it does NOT show.
 */
const state = vi.hoisted(() => ({
    props: {} as Record<string, unknown>,
    url: '/',
}));

vi.mock('@inertiajs/vue3', () => ({
    usePage: () => ({
        props: state.props,
        get url() {
            return state.url;
        },
    }),
}));
vi.mock('vue-sonner', () => ({ toast: { success: vi.fn() } }));
vi.mock('laravel-vue-i18n', () => ({
    trans: (key: string) => key,
}));
vi.mock('@/routes/notification-preferences', () => ({
    edit: () => ({ url: '/settings/notifications' }),
}));

const push = vi.hoisted(() => ({
    enable: vi.fn(),
    refresh: vi.fn(),
}));

vi.mock('./usePushSubscription', () => ({
    usePushSubscription: () => ({
        supported: true,
        permission: ref('default'),
        enabled: ref(false),
        busy: ref(false),
        promptDismissed: ref(false),
        error: ref<string | null>(null),
        refresh: push.refresh,
        enable: push.enable,
        disable: vi.fn(),
    }),
}));

import PushPromptBanner from './PushPromptBanner.vue';

function mountBanner() {
    return mount(PushPromptBanner, {
        global: { mocks: { $t: (k: string) => k } },
    });
}

beforeEach(() => {
    state.props = { auth: { user: { id: 'u1' } }, webPush: { publicKey: 'k' } };
    state.url = '/';
    push.enable.mockReset();
    push.refresh.mockReset();
    window.localStorage.clear();
    vi.stubGlobal('Notification', { permission: 'default' });
});

afterEach(() => {
    vi.unstubAllGlobals();
});

describe('PushPromptBanner', () => {
    it('shows when every condition holds', async () => {
        const wrapper = mountBanner();
        await flushPromises();

        expect(wrapper.find('[role="region"]').exists()).toBe(true);
    });

    it('stays hidden once the permission is decided', async () => {
        vi.stubGlobal('Notification', { permission: 'granted' });
        const wrapper = mountBanner();
        await flushPromises();

        expect(wrapper.find('[role="region"]').exists()).toBe(false);
    });

    it('stays hidden without a VAPID key', async () => {
        state.props = {
            auth: { user: { id: 'u1' } },
            webPush: { publicKey: null },
        };
        const wrapper = mountBanner();
        await flushPromises();

        expect(wrapper.find('[role="region"]').exists()).toBe(false);
    });

    it('stays hidden for a guest', async () => {
        state.props = { auth: { user: null }, webPush: { publicKey: 'k' } };
        const wrapper = mountBanner();
        await flushPromises();

        expect(wrapper.find('[role="region"]').exists()).toBe(false);
    });

    it('stays hidden on the notification settings page', async () => {
        state.url = '/settings/notifications?x=1';
        const wrapper = mountBanner();
        await flushPromises();

        expect(wrapper.find('[role="region"]').exists()).toBe(false);
    });

    it('stays hidden after a recent dismissal but returns after 30 days', async () => {
        window.localStorage.setItem(
            'konventix.pushPrompt.dismissedAt',
            String(Date.now() - 1000),
        );
        let wrapper = mountBanner();
        await flushPromises();
        expect(wrapper.find('[role="region"]').exists()).toBe(false);

        window.localStorage.setItem(
            'konventix.pushPrompt.dismissedAt',
            String(Date.now() - 31 * 24 * 60 * 60 * 1000),
        );
        wrapper = mountBanner();
        await flushPromises();
        expect(wrapper.find('[role="region"]').exists()).toBe(true);
    });

    it('"Not now" stores the dismissal and hides the banner', async () => {
        const wrapper = mountBanner();
        await flushPromises();

        await wrapper.findAll('button')[1].trigger('click');

        expect(
            window.localStorage.getItem('konventix.pushPrompt.dismissedAt'),
        ).not.toBeNull();
        expect(wrapper.find('[role="region"]').exists()).toBe(false);
    });

    it('"Turn on notifications" calls enable with the shared key', async () => {
        const wrapper = mountBanner();
        await flushPromises();

        await wrapper.findAll('button')[0].trigger('click');

        expect(push.enable).toHaveBeenCalledWith('k');
    });
});
