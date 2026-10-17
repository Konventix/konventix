// @vitest-environment jsdom
import { flushPromises, mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';

const inertia = vi.hoisted(() => ({
    delete: vi.fn(),
    ask: vi.fn<(options: { body?: string }) => Promise<boolean>>(),
}));

vi.mock('@inertiajs/vue3', () => ({
    useForm: (data: Record<string, unknown>) => ({
        ...data,
        errors: {},
        processing: false,
        isDirty: false,
        put: vi.fn(),
        defaults: vi.fn(),
    }),
    router: { delete: inertia.delete },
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
    useConfirm: () => inertia.ask,
}));
vi.mock('laravel-vue-i18n', () => ({
    trans: (key: string, values: Record<string, string> = {}) =>
        Object.entries(values).reduce(
            (text, [name, value]) => text.replace(`:${name}`, value),
            key,
        ),
}));

import EscalationGroupEditor from './EscalationGroupEditor.vue';

const mountEditor = (
    members: Konventix.Support.Data.EscalationMemberData[],
    usedBy = 0,
) =>
    mount(EscalationGroupEditor, {
        props: { group: { id: 'g1', name: 'Night shift', members }, usedBy },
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

describe('EscalationGroupEditor', () => {
    it('asks before deleting and reports the deletion', async () => {
        inertia.delete.mockClear();
        inertia.ask.mockReset();
        inertia.ask.mockResolvedValue(true);
        const wrapper = mountEditor([], 2);
        const button = wrapper
            .findAll('button')
            .find((b) => b.text() === 'Delete group');

        await button?.trigger('click');
        await flushPromises();

        expect(inertia.ask).toHaveBeenCalledTimes(1);
        expect(inertia.ask.mock.calls[0][0].body).toContain(
            'Stages using it: 2',
        );

        expect(inertia.delete).toHaveBeenCalledTimes(1);
        expect(inertia.delete.mock.calls[0][0]).toBe('/groups/g1');
    });

    it('deletes nothing when the confirmation is cancelled', async () => {
        inertia.delete.mockClear();
        inertia.ask.mockResolvedValueOnce(false);

        const wrapper = mountEditor([], 0);
        const button = wrapper
            .findAll('button')
            .find((b) => b.text() === 'Delete group');

        await button?.trigger('click');
        await flushPromises();

        expect(inertia.delete).not.toHaveBeenCalled();
    });

    it('asks to remove a deleted account before saving', () => {
        const wrapper = mountEditor([
            { id: 'u9', name: null, email: null, lacksAccess: [] },
        ]);

        expect(wrapper.text()).toContain(
            'Deleted account: remove it before saving.',
        );
    });
});
