// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import { defineComponent, h } from 'vue';
import AdminNavLink from '@/components/admin/AdminNavLink.vue';
import { SidebarProvider } from '@/components/ui/sidebar';

vi.mock('@inertiajs/vue3', () => ({
    Link: defineComponent({
        inheritAttrs: true,
        render() {
            return h('a', this.$attrs, this.$slots.default?.());
        },
    }),
}));

vi.mock('@/composables/useCurrentUrl', () => ({
    useCurrentUrl: () => ({ isCurrentUrl: () => false }),
}));

function mountLink(props: Record<string, unknown>) {
    return mount(
        defineComponent({
            render: () =>
                h(SidebarProvider, null, {
                    default: () =>
                        h(AdminNavLink, {
                            label: 'Events',
                            url: '/admin/events',
                            icon: defineComponent({ render: () => h('i') }),
                            pinned: false,
                            ...props,
                        }),
                }),
        }),
        { global: { mocks: { $t: (key: string) => key } } },
    );
}

describe('AdminNavLink', () => {
    it('shows the g key next to the label so people find it', () => {
        const wrapper = mountLink({ shortcut: 'e' });
        const key = wrapper.get('[data-test=nav-shortcut]');

        expect(key.text()).toBe('g e');
        // The label stays the link's name; the key is decoration for assistive tech.
        expect(key.attributes('aria-hidden')).toBe('true');
    });

    it('shows nothing for an entry without a key, or with plain keys off', () => {
        expect(mountLink({}).find('[data-test=nav-shortcut]').exists()).toBe(
            false,
        );
        expect(
            mountLink({ shortcut: null })
                .find('[data-test=nav-shortcut]')
                .exists(),
        ).toBe(false);
    });

    it('keeps the badge to the right of the key', () => {
        const wrapper = mountLink({ shortcut: 'e', badge: 3 });
        const text = wrapper.get('a').text();

        expect(text.indexOf('g e')).toBeLessThan(text.indexOf('3'));
    });
});
