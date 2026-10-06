// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import MergeAccountsCard from './MergeAccountsCard.vue';

vi.mock('@/routes/admin/users', () => ({
    merge: (id: string) => ({ url: `/admin/users/${id}/merge` }),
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

function mountCard(props: { preview: typeof preview | null; result?: null }) {
    return mount(MergeAccountsCard, {
        props: { userId: 'u1', result: null, ...props },
        global: { mocks: { $t: (key: string) => key } },
    });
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

        await wrapper.find('#merge-email').setValue('another@example.test');

        expect(mergeButton(wrapper)).toBeUndefined();
        expect(wrapper.text()).not.toContain('Brand memberships');

        await wrapper.find('#merge-email').setValue(' other@example.test ');

        expect(mergeButton(wrapper)?.attributes('disabled')).toBeUndefined();
    });

    it('matches the address exactly like the server, case included', async () => {
        const wrapper = mountCard({ preview });

        await wrapper.find('#merge-email').setValue('Other@example.test');

        expect(mergeButton(wrapper)).toBeUndefined();
    });

    it('keeps the live regions mounted when there is nothing to announce', () => {
        const wrapper = mountCard({ preview: null });

        expect(wrapper.find('[aria-live="polite"]').exists()).toBe(true);
        expect(wrapper.find('[role="status"]').exists()).toBe(true);
    });

    it('disables the preview for a blank address', async () => {
        const wrapper = mountCard({ preview: null });

        await wrapper.find('#merge-email').setValue('   ');

        const previewButton = wrapper
            .findAll('button')
            .find((button) => button.text() === 'Preview the merge');

        expect(previewButton?.attributes('disabled')).toBeDefined();
    });
});
