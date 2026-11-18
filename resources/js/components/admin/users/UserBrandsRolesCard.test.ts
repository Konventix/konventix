// @vitest-environment jsdom
import { flushPromises, mount } from '@vue/test-utils';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import UserBrandsRolesCard from './UserBrandsRolesCard.vue';

const { del, post, confirmed } = vi.hoisted(() => ({
    del: vi.fn(),
    post: vi.fn(),
    confirmed: { value: true },
}));

vi.mock('@inertiajs/vue3', () => ({ router: { delete: del, post } }));
vi.mock('@/composables/useConfirm', () => ({
    useConfirm: () => async () => confirmed.value,
}));
vi.mock('laravel-vue-i18n', () => ({ trans: (key: string) => key }));
vi.mock('@/routes/admin/users/roles', () => ({
    assign: (id: string) => ({ url: `/admin/users/${id}/roles` }),
    revoke: (args: { user: string; role: string }) => ({
        url: `/admin/users/${args.user}/roles/${args.role}`,
    }),
}));

const global = { mocks: { $t: (key: string) => key } };

const props = {
    userId: 'u1',
    memberships: [],
    roles: [{ id: 'r1', name: 'Door staff', brand: 'SXLAN' }],
    roleOptions: [{ id: 'r2', name: 'Cashier', brand: 'SXLAN' }],
};

beforeEach(() => {
    del.mockClear();
    post.mockClear();
    confirmed.value = true;
});

describe('UserBrandsRolesCard (#800)', () => {
    it('shows the roles read-only without the role capability', () => {
        const wrapper = mount(UserBrandsRolesCard, {
            props: { ...props, canManageRoles: false },
            global,
        });

        expect(wrapper.text()).toContain('Door staff');
        expect(wrapper.find('[data-test="revoke-role"]').exists()).toBe(false);
        expect(wrapper.find('[data-test="assign-role"]').exists()).toBe(false);
    });

    it('gives the chosen role', async () => {
        const wrapper = mount(UserBrandsRolesCard, {
            props: { ...props, canManageRoles: true },
            global,
        });

        await wrapper.find('select').setValue('r2');
        await wrapper.find('form').trigger('submit');

        expect(post).toHaveBeenCalledWith(
            '/admin/users/u1/roles',
            { role_id: 'r2' },
            expect.objectContaining({ preserveScroll: true }),
        );
    });

    it('gives nothing while no role is chosen', async () => {
        const wrapper = mount(UserBrandsRolesCard, {
            props: { ...props, canManageRoles: true },
            global,
        });

        await wrapper.find('form').trigger('submit');

        expect(post).not.toHaveBeenCalled();
    });

    it('takes a role away only after confirming', async () => {
        const wrapper = mount(UserBrandsRolesCard, {
            props: { ...props, canManageRoles: true },
            global,
        });

        confirmed.value = false;
        await wrapper.find('[data-test="revoke-role"]').trigger('click');
        await flushPromises();
        expect(del).not.toHaveBeenCalled();

        confirmed.value = true;
        await wrapper.find('[data-test="revoke-role"]').trigger('click');
        await flushPromises();
        expect(del).toHaveBeenCalledWith('/admin/users/u1/roles/r1', {
            preserveScroll: true,
        });
    });
});
