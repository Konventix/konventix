// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import type { VueWrapper } from '@vue/test-utils';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, h, nextTick } from 'vue';
import AdminSidebar from '@/components/admin/AdminSidebar.vue';
import { SidebarProvider, SidebarTrigger } from '@/components/ui/sidebar';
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

describe('AdminSidebar footer', () => {
    afterEach(() => {
        wrapper?.unmount();
        wrapper = null;
        vi.unstubAllGlobals();
        document.body.innerHTML = '';
    });

    function stubViewport(mobile: boolean): void {
        vi.stubGlobal('matchMedia', () => ({
            matches: mobile,
            addEventListener() {},
            removeEventListener() {},
            addListener() {},
            removeListener() {},
        }));
    }

    it('shows the cookie settings and the shortcut help on a desktop', () => {
        stubViewport(false);
        const view = mountSidebar();

        expect(view.text()).toContain('Cookie settings');
        expect(view.find('[data-test=shortcut-help-button]').exists()).toBe(
            true,
        );
    });

    it('leaves them to the user menu on a phone', async () => {
        stubViewport(true);
        mountSidebar();

        // The sheet renders into the body and only while it is open.
        const trigger = document.createElement('div');
        document.body.append(trigger);
        const opener = mount(
            defineComponent({
                setup() {
                    return () =>
                        h(SidebarProvider, null, {
                            default: () => [
                                h(AdminSidebar),
                                h(SidebarTrigger, {
                                    'data-test': 'open-sheet',
                                }),
                            ],
                        });
                },
            }),
            {
                attachTo: trigger,
                global: {
                    stubs: {
                        ...stubs,
                        NavUser: { template: '<div data-test="nav-user" />' },
                    },
                    mocks: { $t: (key: string) => key },
                },
            },
        );
        await nextTick();
        await opener.get('[data-test=open-sheet]').trigger('click');

        await vi.waitFor(() =>
            expect(
                document.querySelector('[data-test=nav-user]'),
            ).not.toBeNull(),
        );
        expect(
            document.querySelector('[data-test=shortcut-help-button]'),
        ).toBeNull();
        expect(document.body.textContent).not.toContain('Cookie settings');

        opener.unmount();
    });
});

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

    it('clears the text, brings the menu back and leaves the field on Esc', async () => {
        const view = mountSidebar();
        const field = view.get('input[type=text]');

        await field.setValue('ord');
        (field.element as HTMLInputElement).focus();
        expect(document.activeElement).toBe(field.element);

        await field.trigger('keydown', { key: 'Escape' });

        expect((field.element as HTMLInputElement).value).toBe('');
        expect(document.activeElement).not.toBe(field.element);
        expect(view.findAll('[data-test=item]')).toHaveLength(2);
        expect(view.find('[data-test=search-everything]').exists()).toBe(false);
    });

    it('leaves the empty field on Esc too, as after / or s', async () => {
        const view = mountSidebar();
        const field = view.get('input[type=text]');

        (field.element as HTMLInputElement).focus();
        await field.trigger('keydown', { key: 'Escape' });

        expect(document.activeElement).not.toBe(field.element);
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
