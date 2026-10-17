// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import { defineComponent } from 'vue';
import MergeAccountsCard from './MergeAccountsCard.vue';

vi.mock('@/routes/admin/users', () => ({
    merge: (id: string) => ({ url: `/admin/users/${id}/merge` }),
    search: ({ query }: { query: { q: string } }) => ({
        url: `/admin/users/search?q=${query.q}`,
    }),
}));
vi.mock('@/routes/admin/users/merge', () => ({
    preview: (id: string) => ({ url: `/admin/users/${id}/merge/preview` }),
}));

/**
 * #285: the merge button unlocks only for an address that has a preview, and
 * locks again when the field changes. (A client-side UX gate: the server's
 * ManageUsers gate on the merge route is the security boundary.)
 */
const preview: {
    email: string;
    dryRun: boolean;
    moved: { module: string; what: string; count: number }[];
    conflicts: {
        module: string;
        what: string;
        resolution: string;
        detail: string | null;
    }[];
} = {
    email: 'other@example.test',
    dryRun: true,
    moved: [{ module: 'identity', what: 'Brand memberships', count: 1 }],
    conflicts: [],
};

type Hit = { id: string; name: string; email: string; username: string };

/** Stands in for the real combobox: a button that "picks" the given hit. */
const ComboboxStub = defineComponent({
    props: { id: { type: String, required: true } },
    emits: ['update:modelValue', 'pick'],
    template: '<input :id="id" />',
});

function mountCard(props: { preview: typeof preview | null; result?: null }) {
    return mount(MergeAccountsCard, {
        props: { userId: 'u1', result: null, ...props },
        global: {
            mocks: { $t: (key: string) => key },
            stubs: { UserSearchCombobox: ComboboxStub },
        },
    });
}

async function pickEmail(
    wrapper: ReturnType<typeof mountCard>,
    email: string,
): Promise<void> {
    wrapper
        .findComponent(ComboboxStub)
        .vm.$emit('pick', { id: 'u2', name: 'N', email, username: 'n' });
    await wrapper.vm.$nextTick();
}

const mergeButton = (wrapper: ReturnType<typeof mountCard>) =>
    wrapper
        .findAll('button')
        .find((button) => button.text() === 'Merge into this account');

describe('MergeAccountsCard conflicts', () => {
    it('shows the detail of a conflict next to its translated label', () => {
        const wrapper = mountCard({
            preview: {
                ...preview,
                conflicts: [
                    {
                        module: 'extensibility',
                        what: 'API token issued by the closed account',
                        resolution: 'Still active, review',
                        detail: 'Door scanner (ABC123)',
                    },
                    {
                        module: 'admission',
                        what: 'Presence at an event',
                        resolution: 'Kept.',
                        detail: null,
                    },
                ],
            },
        });

        expect(wrapper.text()).toContain('Door scanner (ABC123)');
        expect(wrapper.text()).toContain('Still active, review');
        expect(wrapper.text()).not.toContain('null');
    });
});

describe('MergeAccountsCard confirm unlock', () => {
    it('offers no merge before a preview exists', () => {
        const wrapper = mountCard({ preview: null });

        expect(mergeButton(wrapper)).toBeUndefined();
    });

    it('unlocks the merge for exactly the previewed address', () => {
        const wrapper = mountCard({ preview });

        expect(mergeButton(wrapper)?.attributes('disabled')).toBeUndefined();
    });

    it('locks again, and hides the list, when the address changes', async () => {
        const wrapper = mountCard({ preview });

        await pickEmail(wrapper, 'another@example.test');

        expect(mergeButton(wrapper)).toBeUndefined();
        expect(wrapper.text()).not.toContain('Brand memberships');

        await pickEmail(wrapper, ' other@example.test ');

        expect(mergeButton(wrapper)?.attributes('disabled')).toBeUndefined();
    });

    it('matches the address exactly like the server, case included', async () => {
        const wrapper = mountCard({ preview });

        await pickEmail(wrapper, 'Other@example.test');

        expect(mergeButton(wrapper)).toBeUndefined();
    });

    it('keeps the live regions mounted when there is nothing to announce', () => {
        const wrapper = mountCard({ preview: null });

        expect(wrapper.find('[aria-live="polite"]').exists()).toBe(true);
        expect(wrapper.find('[role="status"]').exists()).toBe(true);
    });

    it('disables the preview for a blank address', async () => {
        const wrapper = mountCard({ preview: null });

        await pickEmail(wrapper, '   ');

        const previewButton = wrapper
            .findAll('button')
            .find((button) => button.text() === 'Preview the merge');

        expect(previewButton?.attributes('disabled')).toBeDefined();
    });
});

describe('MergeAccountsCard person pick', () => {
    const ada: Hit = {
        id: 'u2',
        name: 'Ada Lovelace',
        email: 'ada@x.test',
        username: 'countess',
    };

    it('shows the picked name and username, and clears them when the field is edited', async () => {
        const wrapper = mountCard({ preview: null });
        const combobox = wrapper.findComponent(ComboboxStub);

        combobox.vm.$emit('update:modelValue', 'u2');
        combobox.vm.$emit('pick', ada);
        await wrapper.vm.$nextTick();

        expect(wrapper.text()).toContain('Ada Lovelace');
        expect(wrapper.text()).toContain('@countess');

        combobox.vm.$emit('update:modelValue', '');
        await wrapper.vm.$nextTick();

        expect(wrapper.text()).not.toContain('Ada Lovelace');
        expect(
            wrapper
                .findAll('button')
                .find((button) => button.text() === 'Preview the merge')
                ?.attributes('disabled'),
        ).toBeDefined();
    });

    it('previews the picked address', async () => {
        const wrapper = mountCard({
            preview: { ...preview, email: 'ada@x.test' },
        });

        wrapper.findComponent(ComboboxStub).vm.$emit('pick', ada);
        await wrapper.vm.$nextTick();

        expect(mergeButton(wrapper)?.attributes('disabled')).toBeUndefined();
    });
});
