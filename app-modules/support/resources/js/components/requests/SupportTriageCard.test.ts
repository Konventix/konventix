// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import { reactive } from 'vue';

vi.mock('@inertiajs/vue3', () => ({
    useForm: (data: Record<string, unknown>) =>
        reactive({
            ...data,
            errors: {},
            processing: false,
            isDirty: false,
            patch: vi.fn(),
        }),
}));
vi.mock('laravel-vue-i18n', () => ({
    trans: (key: string) => key,
}));
vi.mock('@/composables/useUnsavedChanges', () => ({
    useUnsavedChanges: () => undefined,
}));
vi.mock('@/routes/admin/support/requests', () => {
    const route = (id: string) => ({ url: `/requests/${id}` });

    return {
        assignee: route,
        knownIssue: route,
        externalReference: route,
        state: route,
    };
});

import SupportTriageCard from './SupportTriageCard.vue';

const ada = '01k5mz6v4n8yq2w3j7r9t1x0ab';
const gone = '01k5mz6v4n8yq2w3j7r9t1x0zz';

function mountCard(extra: Record<string, unknown> = {}) {
    return mount(SupportTriageCard, {
        props: {
            requestId: 'r1',
            state: 'seen',
            allowedNext: [],
            assignedToUserId: null,
            assignees: [
                {
                    id: ada,
                    name: 'Ada Lovelace',
                    email: 'ada@example.test',
                    username: 'countess',
                },
                { id: gone, name: null, email: null, username: null },
            ],
            currentUserId: ada,
            isKnownIssue: false,
            knownIssueNotice: null,
            externalReference: null,
            ...extra,
        },
        global: { mocks: { $t: (key: string) => key } },
    });
}

describe('the assignee picker', () => {
    it('lists names, not ids, and marks the current user', () => {
        const texts = mountCard()
            .findAll('#support-assignee option')
            .map((option) => option.text());

        expect(texts).toContain(
            'Ada Lovelace @countess (ada@example.test) (you)',
        );
        expect(texts).toContain('Deleted account');
        expect(texts).not.toContain(ada);
        expect(texts).not.toContain(gone);
    });
});

describe('a former assignee', () => {
    it('stays selected as a disabled option instead of showing Unassigned', () => {
        const wrapper = mountCard({
            assignedToUserId: 'former',
            formerAssignee: {
                id: 'former',
                name: 'Grace Hopper',
                email: 'grace@example.test',
            },
        });
        const select = wrapper.get('#support-assignee')
            .element as HTMLSelectElement;
        const option = wrapper
            .findAll('#support-assignee option')
            .find((o) => o.attributes('value') === 'former');

        expect(option?.text()).toContain('Grace Hopper');
        expect(option?.attributes('disabled')).toBeDefined();
        expect(select.value).toBe('former');
    });
});
