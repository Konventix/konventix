// @vitest-environment jsdom
import { flushPromises, mount } from '@vue/test-utils';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { reactive } from 'vue';

/**
 * The group name field (ADR-0090, D-RES-14): the buyer's on their own page and
 * the organiser's in the plan view's details. One `PUT` to the address it is
 * given, the limit as the input's `maxlength`, the server's refusal under the
 * field, and a read-only line once the event has started.
 */
const form = vi.hoisted(() => ({ instance: null as unknown }));

vi.mock('@inertiajs/vue3', () => ({
    useForm: (initial: { groupName: string }) => {
        const state = reactive({
            groupName: initial.groupName,
            errors: {} as Record<string, string>,
            processing: false,
            isDirty: false,
            put: vi.fn((url: string, options: { onSuccess?: () => void }) => {
                state.processing = false;
                options.onSuccess?.();
            }),
            defaults: vi.fn(() => ({ reset: vi.fn() })),
            reset: vi.fn(),
        });
        form.instance = state;

        return state;
    },
}));
vi.mock('@/composables/useFormField', () => ({
    useFormField: () => ({
        id: 'groupName',
        errorId: 'groupName-error',
        hintId: 'groupName-hint',
        inputAttrs: () => ({ id: 'groupName' }),
        describedBy: () => 'groupName-hint',
    }),
    focusFirstInvalid: vi.fn(),
}));

import RowGroupNameForm from './RowGroupNameForm.vue';

const global = {
    mocks: {
        $t: (key: string, replace: Record<string, string> = {}) =>
            Object.entries(replace).reduce(
                (text, [name, value]) => text.replace(`:${name}`, value),
                key,
            ),
    },
};

function mountForm(props: Record<string, unknown> = {}) {
    return mount(RowGroupNameForm, {
        props: {
            url: '/my/registrations/r1/seat/group-name',
            groupName: 'Clan XY',
            maxLength: 40,
            canEdit: true,
            scope: 'test',
            ...props,
        },
        global,
    });
}

beforeEach(() => {
    form.instance = null;
});

describe('RowGroupNameForm', () => {
    it('offers the field with the limit, and says the name is public', () => {
        const wrapper = mountForm();
        const input = wrapper.get('input');

        expect(input.attributes('maxlength')).toBe('40');
        expect((input.element as HTMLInputElement).value).toBe('Clan XY');
        expect(wrapper.get('#groupName-hint').text()).toContain(
            'Shown on the public seat plan',
        );
        expect(wrapper.get('#groupName-hint').text()).toContain(
            '40 characters',
        );
    });

    it('puts the name to the address it was given and tells the host it is saved', async () => {
        const wrapper = mountForm();

        await wrapper.get('form').trigger('submit');
        await flushPromises();

        const instance = form.instance as {
            put: ReturnType<typeof vi.fn>;
        };

        expect(instance.put).toHaveBeenCalledWith(
            '/my/registrations/r1/seat/group-name',
            expect.objectContaining({ preserveScroll: true }),
        );
        expect(wrapper.emitted('saved')).toHaveLength(1);
    });

    it('shows the refusal of the server under the field', async () => {
        const wrapper = mountForm();
        (form.instance as { errors: Record<string, string> }).errors = {
            groupName: 'The group name may be at most 40 characters long.',
        };
        await flushPromises();

        expect(wrapper.text()).toContain(
            'The group name may be at most 40 characters long.',
        );
    });

    it('is a line of text, with no field, once the buyer can no longer change it', () => {
        const wrapper = mountForm({ canEdit: false });

        expect(wrapper.find('form').exists()).toBe(false);
        expect(
            wrapper.get('[data-test="row-group-name-readonly"]').text(),
        ).toBe('Group name: Clan XY');
        expect(mountForm({ canEdit: false, groupName: null }).text()).toContain(
            'No group name',
        );
    });
});
