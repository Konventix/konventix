// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import { defineComponent, h } from 'vue';
import UserMenuContent from '@/components/UserMenuContent.vue';

const props: { accountNav: never[]; consoleUrl?: string | null } = {
    accountNav: [],
};

vi.mock('@inertiajs/vue3', () => ({
    Link: defineComponent({
        props: { href: { type: String, default: '' } },
        setup:
            (p, { slots }) =>
            () =>
                h('a', { href: p.href }, slots.default?.()),
    }),
    usePage: () => ({ props }),
}));

vi.mock('@/routes', () => ({ logout: () => '/logout' }));
vi.mock('@/routes/profile', () => ({ edit: () => '/profile' }));
vi.mock('@/routes/settings', () => ({ index: () => '/settings' }));
vi.mock('@/lib/navIcons', () => ({ iconFor: () => null }));
vi.mock('@/components/UserInfo.vue', () => ({
    default: defineComponent({ render: () => h('span') }),
}));

const user = { id: '1', name: 'Mara', username: 'mara' } as never;

describe('UserMenuContent console entry (#791)', () => {
    it.each(['plain', 'menu'] as const)(
        'links the console in the %s presentation when a URL is shared',
        (variant) => {
            props.consoleUrl = 'https://admin.example.test';
            const wrapper = mount(UserMenuContent, {
                props: { user, variant },
                global: {
                    stubs: {
                        DropdownMenuLabel: { template: '<div><slot /></div>' },
                        DropdownMenuGroup: { template: '<div><slot /></div>' },
                        DropdownMenuSeparator: { template: '<hr />' },
                        DropdownMenuItem: { template: '<div><slot /></div>' },
                    },
                    mocks: { $t: (k: string) => k },
                },
            });

            const link = wrapper.find('[data-test="console-link"]');
            expect(link.exists()).toBe(true);
            expect(link.attributes('href')).toBe('https://admin.example.test');
            expect(link.text()).toBe('Console');
        },
    );

    it('renders no entry without a URL', () => {
        props.consoleUrl = null;
        const wrapper = mount(UserMenuContent, {
            props: { user, variant: 'plain' },
            global: { mocks: { $t: (k: string) => k } },
        });

        expect(wrapper.find('[data-test="console-link"]').exists()).toBe(false);
    });
});
