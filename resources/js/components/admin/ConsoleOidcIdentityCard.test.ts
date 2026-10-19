// @vitest-environment jsdom
import { flushPromises, mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import ConsoleOidcIdentityCard from './ConsoleOidcIdentityCard.vue';

const { remove } = vi.hoisted(() => ({ remove: vi.fn() }));

vi.mock('@inertiajs/vue3', () => ({ router: { delete: remove } }));
vi.mock('@/composables/useConfirm', () => ({
    useConfirm: () => async () => true,
}));
vi.mock('@/routes/admin/users/console-oidc', () => ({
    destroy: (id: string) => ({ url: `/admin/users/${id}/console-oidc` }),
}));
vi.mock('laravel-vue-i18n', () => ({ trans: (key: string) => key }));

function mountCard(canManage: boolean) {
    return mount(ConsoleOidcIdentityCard, {
        props: {
            userId: 'u1',
            identity: {
                subject: 'https://idp.test/|subject-1',
                linkedAt: '2026-10-19T10:00:00Z',
            },
            canManage,
        },
        global: { mocks: { $t: (key: string) => key } },
    });
}

describe('ConsoleOidcIdentityCard', () => {
    it('shows the identity read-only without the capability', () => {
        const wrapper = mountCard(false);

        expect(wrapper.text()).toContain('https://idp.test/|subject-1');
        expect(wrapper.find('button').exists()).toBe(false);
    });

    it('removes the connection after the confirmation', async () => {
        const wrapper = mountCard(true);

        await wrapper.find('button').trigger('click');
        await flushPromises();

        expect(remove).toHaveBeenCalledWith('/admin/users/u1/console-oidc', {
            preserveScroll: true,
        });
    });
});
