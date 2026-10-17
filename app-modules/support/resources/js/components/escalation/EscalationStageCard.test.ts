// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import { nextTick } from 'vue';

vi.mock('@/components/admin/UserSearchCombobox.vue', () => ({
    default: { template: '<div />' },
}));

import EscalationStageCard from './EscalationStageCard.vue';

const stage = {
    key: 'k',
    delayMinutes: 30,
    pauseAtNight: true,
    userIds: ['u1'],
    groupIds: ['g2'],
    roleKeys: ['name:Technik', 'name:Gone'],
};

const groups = [
    {
        id: 'g1',
        name: 'Night shift',
        members: [
            { id: 'u1', name: 'Ada', email: 'a@x.test', lacksAccess: [] },
        ],
    },
    { id: 'g2', name: 'Empty', members: [] },
];

const roles = [
    {
        key: 'name:Technik',
        label: 'Technik',
        presentOn: ['Sxlan'],
        missingOn: ['Lanparty'],
        lacksAccess: [],
        holderCount: 2,
    },
];

const mountCard = (
    index: number,
    info: Record<
        string,
        { name: string | null; email: string | null; lacksAccess: string[] }
    > = { u1: { name: 'Ada', email: 'a@x.test', lacksAccess: [] } },
    stageOverride: Partial<typeof stage> = {},
) =>
    mount(EscalationStageCard, {
        props: {
            stage: { ...stage, ...stageOverride },
            groups,
            roles,
            index,
            count: 3,
            info,
            firstMin: 0,
            min: 5,
            max: 10080,
        },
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

describe('EscalationStageCard', () => {
    it('names the current stage in every label after the index changes', async () => {
        const wrapper = mountCard(0);

        await wrapper.setProps({ index: 2 });

        const labels = wrapper
            .findAll('button[aria-label]')
            .map((button) => button.attributes('aria-label'));

        expect(labels).toContain('Move escalation stage 3 up');
        expect(labels).toContain('Remove escalation stage 3');
        expect(labels).toContain('Remove Ada from stage 3');
        expect(labels.some((label) => label?.includes('stage 1'))).toBe(false);
    });

    it('lets stage one edit its delay from 0 and its night pause', () => {
        const wrapper = mountCard(0);

        expect(wrapper.find('input#stage-delay-k').attributes('min')).toBe('0');
        expect(wrapper.find('#stage-pause-k').exists()).toBe(true);
        expect(wrapper.text()).toContain('Minutes after the request arrived');
        expect(wrapper.text()).toContain('0 means immediately.');
    });

    it('keeps the minimum for a later stage', () => {
        const wrapper = mountCard(1);

        expect(wrapper.find('input#stage-delay-k').attributes('min')).toBe('5');
        expect(wrapper.text()).toContain('Minutes after the previous stage');
    });

    it('asks to remove a deleted account before saving', () => {
        const wrapper = mountCard(0, {
            u1: { name: null, email: null, lacksAccess: [] },
        });

        expect(wrapper.text()).toContain(
            'Deleted account: remove it before saving.',
        );
    });

    it('does not nag about an account that still exists', () => {
        expect(mountCard(0).text()).not.toContain('Deleted account');
    });

    it('lists groups and roles with their warnings', () => {
        const text = mountCard(0).text();

        expect(text).toContain('Empty group');
        expect(text).toContain('Not on: Lanparty');
        expect(text).toContain('Sxlan');
        expect(text).toContain(
            'Role no longer exists: remove it before saving.',
        );
    });

    it('adds a group from the picker and resets the picker', async () => {
        const wrapper = mountCard(0);
        const select = wrapper.find('#stage-group-k');
        const values = select.findAll('option').map((o) => o.element.value);

        expect(values).toContain('g1');
        expect(values).not.toContain('g2');

        await select.setValue('g1');
        await nextTick();

        expect(wrapper.emitted('addGroup')).toEqual([['g1']]);
        expect((select.element as HTMLSelectElement).value).toBe('');
    });

    it('warns when the stage notifies nobody', () => {
        const text = 'This stage notifies nobody.';

        expect(
            mountCard(0, undefined, {
                userIds: [],
                groupIds: ['g2'],
                roleKeys: [],
            }).text(),
        ).toContain(text);
        expect(mountCard(0).text()).not.toContain(text);
    });
});
