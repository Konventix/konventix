// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { nextTick } from 'vue';

const form = vi.hoisted(() => ({
    dirty: false,
    defaults: vi.fn(),
}));

vi.mock('@inertiajs/vue3', async () => {
    const { reactive } = await import('vue');

    return {
        Head: { template: '<div />' },
        useForm: (data: Record<string, unknown>) =>
            reactive({
                ...data,
                errors: {},
                processing: false,
                get isDirty() {
                    return form.dirty;
                },
                defaults: form.defaults,
                transform: () => ({ put: vi.fn() }),
            }),
    };
});
vi.mock('laravel-vue-i18n', () => ({ trans: (key: string) => key }));
vi.mock('@/composables/useConfirm', () => ({ useConfirm: () => vi.fn() }));
vi.mock('@/composables/useUnsavedChanges', () => ({
    useUnsavedChanges: () => ({}),
}));
vi.mock('@/routes/admin/support/escalation', () => ({
    update: () => ({ url: '/escalation' }),
}));
vi.mock('@/components/admin/AdminPageHeader.vue', () => ({
    default: { template: '<div />' },
}));
vi.mock('../../../components/escalation/EscalationGroupsCard.vue', () => ({
    default: { template: '<div />' },
}));
vi.mock('../../../components/escalation/EscalationStageCard.vue', () => ({
    default: {
        props: ['stage'],
        template: '<div class="stage">{{ stage.groupIds.join(",") }}</div>',
    },
}));

import Index from './Index.vue';

const group = (id: string) => ({ id, name: id, members: [] });

const mountPage = () =>
    mount(Index, {
        props: {
            stages: [
                {
                    position: 1,
                    delayMinutes: 0,
                    pauseAtNight: false,
                    members: [],
                    groupIds: ['g1', 'g2'],
                    roleKeys: [],
                },
            ],
            groups: [group('g1'), group('g2')],
            roles: [],
            limits: {
                firstMinDelay: 0,
                minDelay: 5,
                maxDelay: 100,
                maxStages: 5,
                secondDefault: 30,
                laterDefault: 240,
            },
        },
        global: { mocks: { $t: (key: string) => key } },
    });

describe('escalation page', () => {
    beforeEach(() => {
        form.defaults.mockClear();
    });

    it('drops a vanished group from a clean draft without a false unsaved state', async () => {
        form.dirty = false;
        const wrapper = mountPage();

        await wrapper.setProps({ groups: [group('g2')] });
        await nextTick();

        expect(wrapper.find('.stage').text()).toBe('g2');
        expect(form.defaults).toHaveBeenCalledTimes(1);
    });

    it('drops a vanished group from a dirty draft and keeps the edits unsaved', async () => {
        form.dirty = true;
        const wrapper = mountPage();

        await wrapper.setProps({ groups: [group('g1')] });
        await nextTick();

        expect(wrapper.find('.stage').text()).toBe('g1');
        expect(form.defaults).not.toHaveBeenCalled();
    });
});
