// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import { defineComponent, h } from 'vue';

// Wayfinder is stubbed under vitest (`vitest.config.ts`): this test names the address it expects.
vi.mock(
    '@/actions/Konventix/Resources/Http/Controllers/RowGroupNameController',
    () => ({
        default: {
            update: {
                url: (registration: string) =>
                    `/my/registrations/${registration}/seat/group-name`,
            },
        },
    }),
);

import RowGroupNameSlot from './RowGroupNameSlot.vue';

/**
 * Resources' second contribution to "Meine Registrierung" (ADR-0090,
 * D-RES-14): nothing without a row ticket, the group name field with the row's
 * name for its buyer, the address from Wayfinder.
 */
type Group = Konventix.Resources.Data.RowGroupFormData;

const Form = defineComponent({
    props: ['url', 'groupName', 'maxLength', 'canEdit', 'scope'],
    setup(props) {
        return () =>
            h('div', {
                'data-test': 'form',
                'data-url': props.url,
                'data-can-edit': String(props.canEdit),
            });
    },
});

const group: Group = {
    registrationId: 'reg-1',
    groupName: 'Clan XY',
    rowLabel: 'Reihe 3',
    canEdit: true,
    maxLength: 40,
};

function mountSlot(value: Group | null) {
    return mount(RowGroupNameSlot, {
        props: { group: value },
        global: {
            mocks: {
                $t: (key: string, replace: Record<string, string> = {}) =>
                    Object.entries(replace).reduce(
                        (text, [name, v]) => text.replace(`:${name}`, v),
                        key,
                    ),
            },
            stubs: { RowGroupNameForm: Form },
        },
    });
}

describe('RowGroupNameSlot', () => {
    it('renders nothing for a registration that is not a row ticket', () => {
        expect(mountSlot(null).find('section').exists()).toBe(false);
    });

    it("names the row and puts the form at the buyer's address", () => {
        const wrapper = mountSlot(group);

        expect(wrapper.get('h2').text()).toBe('Your row: Reihe 3');
        expect(
            wrapper.get('[data-test="form"]').attributes('data-url'),
        ).toContain('/my/registrations/reg-1/seat/group-name');
        expect(
            wrapper.get('[data-test="form"]').attributes('data-can-edit'),
        ).toBe('true');
    });

    it('passes on that the event has started', () => {
        const wrapper = mountSlot({ ...group, canEdit: false });

        expect(
            wrapper.get('[data-test="form"]').attributes('data-can-edit'),
        ).toBe('false');
    });
});
