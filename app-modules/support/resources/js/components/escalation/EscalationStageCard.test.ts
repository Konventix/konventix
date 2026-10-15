// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';

vi.mock(
    '../../../../../platform/resources/js/components/admin/UserSearchCombobox.vue',
    () => ({ default: { template: '<div />' } }),
);

import EscalationStageCard from './EscalationStageCard.vue';

const stage = {
    key: 'k',
    delayMinutes: 30,
    pauseAtNight: true,
    userIds: ['u1'],
};

const mountCard = (index: number) =>
    mount(EscalationStageCard, {
        props: {
            stage,
            index,
            count: 3,
            info: { u1: { name: 'Ada', email: 'a@x.test', lacksAccess: [] } },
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
});
