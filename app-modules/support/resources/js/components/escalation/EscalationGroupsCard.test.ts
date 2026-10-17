// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';

const inertia = vi.hoisted(() => ({
    post: vi.fn(),
}));

vi.mock('@inertiajs/vue3', () => ({
    useForm: (data: Record<string, unknown>) => ({
        ...data,
        errors: {},
        processing: false,
        isDirty: false,
        post: inertia.post,
        reset: vi.fn(),
        defaults: vi.fn(),
    }),
    router: { delete: vi.fn() },
}));
vi.mock('@/routes/admin/support/escalation/groups', () => ({
    store: () => ({ url: '/groups' }),
    update: (id: string) => ({ url: `/groups/${id}` }),
    destroy: (id: string) => ({ url: `/groups/${id}` }),
}));
vi.mock('@/routes/admin/support/escalation', () => ({
    members: () => ({ url: '/members' }),
}));
vi.mock('@/components/admin/UserSearchCombobox.vue', () => ({
    default: { template: '<div />' },
}));
vi.mock('@/composables/useUnsavedChanges', () => ({
    useUnsavedChanges: () => ({}),
}));
vi.mock('@/composables/useConfirm', () => ({
    useConfirm: () => async () => true,
}));
vi.mock('laravel-vue-i18n', () => ({ trans: (key: string) => key }));

import EscalationGroupsCard from './EscalationGroupsCard.vue';

const mountCard = (groups: Konventix.Support.Data.EscalationGroupData[] = []) =>
    mount(EscalationGroupsCard, {
        props: { groups, usage: {} },
        global: {
            mocks: {
                $t: (key: string, values: Record<string, string> = {}) =>
                    Object.entries(values).reduce(
                        (text, [name, value]) =>
                            text.replace(`:${name}`, value),
                        key,
                    ),
            },
        },
    });

describe('EscalationGroupsCard', () => {
    it('creates a group and keeps the page state', async () => {
        const wrapper = mountCard();

        await wrapper.find('#new-group-name').setValue('Night shift');
        await wrapper.find('form').trigger('submit');

        expect(inertia.post).toHaveBeenCalledTimes(1);
        expect(inertia.post.mock.calls[0][0]).toBe('/groups');
        expect(inertia.post.mock.calls[0][1]).toMatchObject({
            preserveState: true,
        });
    });

    it('says so when there are no groups', () => {
        expect(mountCard().text()).toContain('No groups yet.');
    });
});
