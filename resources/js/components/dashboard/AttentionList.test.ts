// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import AttentionList from './AttentionList.vue';

/**
 * The "needs attention" list (#503): links with counts, the age of the
 * oldest, "All done" when empty, and a reload of only `attention` every
 * minute while an event of the selected brand runs.
 */
const inertia = vi.hoisted(() => ({
    reload: vi.fn(),
    page: {
        props: {
            admin: {
                selection: {
                    brandId: null as string | null,
                    running: [] as {
                        id: string;
                        name: string;
                        brandId: string;
                        slug: string;
                    }[],
                },
            },
        },
    },
}));

vi.mock('@inertiajs/vue3', () => ({
    usePage: () => inertia.page,
    router: { reload: inertia.reload },
    Link: { props: ['href'], template: '<a :href="href"><slot /></a>' },
}));

const item = (overrides: Record<string, unknown> = {}) => ({
    key: 'support.open',
    label: 'Open support requests',
    count: 4,
    oldestAt: null,
    url: '/admin/support-requests',
    severity: 'info',
    ...overrides,
});

function mountList(items: ReturnType<typeof item>[]) {
    return mount(AttentionList, {
        props: { items },
        global: {
            mocks: {
                $t: (key: string, replace?: Record<string, string>) =>
                    Object.entries(replace ?? {}).reduce(
                        (text, [name, value]) =>
                            text.replace(`:${name}`, value),
                        key,
                    ),
            },
        },
    });
}

describe('AttentionList', () => {
    beforeEach(() => {
        vi.useFakeTimers();
        inertia.reload.mockReset();
        inertia.page.props.admin.selection.running = [];
        Object.defineProperty(document, 'visibilityState', {
            configurable: true,
            get: () => 'visible',
        });
    });

    afterEach(() => {
        vi.useRealTimers();
    });

    it('links every item with its count and marks a warning', () => {
        const wrapper = mountList([
            item({
                key: 'support.unseen',
                label: 'Unseen support requests',
                count: 2,
                oldestAt: '2026-10-15T09:00:00+00:00',
                url: '/admin/support-requests?state=received',
                severity: 'warning',
            }),
            item(),
        ]);

        const links = wrapper.findAll('a');
        expect(links).toHaveLength(2);
        expect(links[0].attributes('href')).toBe(
            '/admin/support-requests?state=received',
        );
        expect(links[0].text()).toContain('Unseen support requests');
        expect(links[0].text()).toContain('Oldest since');
        expect(
            links[0].find('[data-test="attention-count"]').classes(),
        ).toContain('text-warning');
        expect(links[1].find('[data-test="attention-count"]').text()).toBe('4');
        expect(links[1].text()).not.toContain('Oldest since');
    });

    it('says all is done when nothing needs attention', () => {
        const wrapper = mountList([]);

        expect(wrapper.find('[role="status"]').text()).toBe('All done');
    });

    it('reloads only the attention prop every minute while an event of the selection runs', async () => {
        inertia.page.props.admin.selection.running = [
            { id: 'e1', name: 'LAN', brandId: 'brand-a', slug: 'lan' },
        ];
        mountList([item()]);

        await vi.advanceTimersByTimeAsync(60_000);

        expect(inertia.reload).toHaveBeenCalledWith({ only: ['attention'] });
    });

    it('does not reload while nothing runs', async () => {
        mountList([item()]);

        await vi.advanceTimersByTimeAsync(180_000);

        expect(inertia.reload).not.toHaveBeenCalled();
    });
});
