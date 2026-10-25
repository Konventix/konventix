// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';
import AssignmentChip from './AssignmentChip.vue';

const own = {
    id: 'a1',
    userId: 'u1',
    displayName: 'Ada',
    username: 'ada',
    state: 'accepted',
    mine: true,
    assignedByName: null,
} as never;

function mountChip(props: { canGiveBack: boolean; canManage: boolean }) {
    return mount(AssignmentChip, {
        props: {
            assignment: own,
            canTake: false,
            canAssign: false,
            requiresApproval: false,
            ...props,
        },
        global: { mocks: { $t: (k: string) => k } },
    });
}

describe('AssignmentChip own chip (#371)', () => {
    it('lets a lead without claim-own-shifts release their own chip', () => {
        const wrapper = mountChip({ canGiveBack: false, canManage: true });

        expect(wrapper.text()).toContain('Release from shift');
    });

    it('offers a helper only the give-back on their own chip', () => {
        const wrapper = mountChip({ canGiveBack: true, canManage: false });

        expect(wrapper.text()).toContain('Give back');
        expect(wrapper.text()).not.toContain('Release from shift');
    });

    it('offers nothing when the viewer can neither give back nor manage', () => {
        expect(
            mountChip({ canGiveBack: false, canManage: false }).findAll(
                'button',
            ),
        ).toHaveLength(0);
    });
});
