// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import type { VueWrapper } from '@vue/test-utils';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, h } from 'vue';
import AdminSidebar from '@/components/admin/AdminSidebar.vue';
import { SidebarProvider } from '@/components/ui/sidebar';
import { useSearchPalette } from '@/composables/useSearchPalette';

vi.mock('@inertiajs/vue3', () => ({
    Link: defineComponent({ render: () => h('a') }),
    router: { visit: vi.fn(), on: () => () => {} },
    usePage: () => ({
        props: {
            admin: {
                operatorName: 'SXLAN',
                dashboardUrl: '/admin',
                instance: null,
                navigation: [
                    {
                        module: 'commerce',
                        group: 'commerce',
                        label: 'Orders',
                        labelSource: 'Orders',
                        url: '/admin/orders',
                        icon: null,
                        order: 1,
                        external: false,
                        badge: null,
                    },
                    {
                        module: 'event',
                        group: 'event',
                        label: 'Venues',
                        labelSource: 'Venues',
                        url: '/admin/venues',
                        icon: null,
                        order: 2,
                        external: false,
                        badge: null,
                    },
                ],
            },
        },
    }),
}));

vi.mock('@/composables/useAdminFavorites', () => ({
    useAdminFavorites: () => ({
        favorites: { value: [] },
        isPinned: () => false,
        toggle: vi.fn(),
        reorder: vi.fn(),
    }),
}));

vi.mock('@/lib/navIcons', () => ({ iconFor: () => null }));

const stubs = {
    AdminFavoritesNav: true,
    AdminInstanceVersion: true,
    NavUser: true,
    AppLogoIcon: true,
    AdminNavGroup: { template: '<div data-test="group"><slot /></div>' },
    AdminNavLink: {
        props: ['label'],
        template: '<a data-test="item">{{ label }}</a>',
    },
};

let wrapper: VueWrapper | null = null;

function mountSidebar() {
    wrapper = mount(
        defineComponent({
            render: () =>
                h(SidebarProvider, null, { default: () => h(AdminSidebar) }),
        }),
        {
            attachTo: document.body,
            global: {
                stubs,
                mocks: {
                    $t: (key: string, params?: Record<string, string>) =>
                        Object.entries(params ?? {}).reduce(
                            (text, [name, value]) =>
                                text.replace(`:${name}`, value),
                            key,
                        ),
                },
            },
        },
    );

    return wrapper;
}

describe('AdminSidebar search field', () => {
    beforeEach(() => {
        vi.stubGlobal('fetch', vi.fn());
        vi.stubGlobal('matchMedia', () => ({
            matches: false,
            addEventListener() {},
            removeEventListener() {},
            addListener() {},
            removeListener() {},
        }));
    });

    afterEach(() => {
        wrapper?.unmount();
        wrapper = null;
        useSearchPalette().close();
        vi.unstubAllGlobals();
        document.body.innerHTML = '';
    });

    it('filters the menu while typing and sends nothing', async () => {
        const view = mountSidebar();

        await view.get('input[type=text]').setValue('ord');

        expect(
            view.findAll('[data-test=item]').map((item) => item.text()),
        ).toEqual(['Orders']);
        expect(fetch).not.toHaveBeenCalled();
        expect(useSearchPalette().isOpen.value).toBe(false);
    });

    it('shows "Search everything for …" at the top of the filtered menu, also when no menu item matches', async () => {
        const view = mountSidebar();

        expect(view.find('[data-test=search-everything]').exists()).toBe(false);

        await view.get('input[type=text]').setValue('ord');
        const row = view.get('[data-test=search-everything]');
        expect(row.text()).toContain('Search everything for “ord”');
        // Above the groups.
        const html = view.html();
        expect(html.indexOf('data-test="search-everything"')).toBeLessThan(
            html.indexOf('data-test="group"'),
        );

        await view.get('input[type=text]').setValue('mara');
        expect(view.findAll('[data-test=item]')).toHaveLength(0);
        expect(view.get('[data-test=search-everything]').text()).toContain(
            '“mara”',
        );
        expect(view.text()).toContain('No menu item matches.');
        expect(fetch).not.toHaveBeenCalled();
    });

    it('opens the palette with the typed text on Enter, on the button and on the row', async () => {
        const view = mountSidebar();
        const palette = useSearchPalette();

        await view.get('input[type=text]').setValue('  mara ');
        await view.get('form[role=search]').trigger('submit');
        expect(palette.isOpen.value).toBe(true);
        expect(palette.initialTerm.value).toBe('mara');

        palette.close();
        await view.get('[data-test=search-everything-button]').trigger('click');
        expect(palette.isOpen.value).toBe(true);

        palette.close();
        await view.get('[data-test=search-everything]').trigger('click');
        expect(palette.isOpen.value).toBe(true);
        expect(palette.initialTerm.value).toBe('mara');
    });
});
