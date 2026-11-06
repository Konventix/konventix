// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import type { VueWrapper } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, h, nextTick } from 'vue';
import NavUser from '@/components/NavUser.vue';
import { SidebarProvider } from '@/components/ui/sidebar';
import { useCookieSettingsDialog } from '@/composables/useCookieSettingsDialog';
import { useShortcutHelp } from '@/composables/useShortcutHelp';

vi.mock('@inertiajs/vue3', () => ({
    Link: defineComponent({ render: () => h('a') }),
    router: { flushAll: vi.fn() },
    usePage: () => ({
        props: {
            auth: { user: { id: '1', name: 'Mara', username: 'mara' } },
            accountNav: [],
            admin: {
                shortcuts: true,
                navigation: [],
                instance: {
                    version: '0.41.2',
                    commit: null,
                    shortCommit: null,
                    builtAt: null,
                },
            },
        },
    }),
}));

vi.mock('@/routes', () => ({ logout: () => '/logout' }));
vi.mock('@/routes/profile', () => ({ edit: () => '/profile' }));
vi.mock('@/routes/settings', () => ({ index: () => '/settings' }));
vi.mock('@/lib/navIcons', () => ({ iconFor: () => null }));

/**
 * The menu renders in place and always, so this reads what it holds. The
 * listener for `closeAutoFocus` lands on the content's element, where a test
 * can fire the event reka fires once the menu has finished closing.
 */
vi.mock('@/components/ui/dropdown-menu', async () => {
    const { defineComponent: define, h: render } = await import('vue');
    const passthrough = (tag: string, marker?: string) =>
        define({
            inheritAttrs: false,
            emits: ['select'],
            setup:
                (
                    _: unknown,
                    {
                        slots,
                        attrs,
                        emit,
                    }: { slots: any; attrs: any; emit: any },
                ) =>
                () =>
                    render(
                        tag,
                        {
                            ...attrs,
                            ...(marker ? { [marker]: '' } : {}),
                            onClick: () => emit('select'),
                        },
                        slots.default?.(),
                    ),
        });

    return {
        DropdownMenu: passthrough('div'),
        DropdownMenuContent: passthrough('div', 'data-menu'),
        DropdownMenuGroup: passthrough('div'),
        DropdownMenuItem: passthrough('button'),
        DropdownMenuLabel: passthrough('div'),
        DropdownMenuSeparator: passthrough('hr'),
        DropdownMenuShortcut: passthrough('span'),
        DropdownMenuTrigger: passthrough('div'),
    };
});

let wrapper: VueWrapper | null = null;

async function mountMenu(mobile: boolean): Promise<VueWrapper> {
    vi.stubGlobal('matchMedia', () => ({
        matches: mobile,
        addEventListener() {},
        removeEventListener() {},
        addListener() {},
        removeListener() {},
    }));

    wrapper = mount(
        defineComponent({
            render: () =>
                h(SidebarProvider, null, { default: () => h(NavUser) }),
        }),
        {
            attachTo: document.body,
            global: {
                stubs: { UserInfo: true },
                mocks: {
                    $t: (key: string, values?: Record<string, string>) =>
                        key.replace(
                            /:(\w+)/g,
                            (_match, name) => values?.[name] ?? '',
                        ),
                },
            },
        },
    );

    await nextTick();

    return wrapper;
}

function finishClosing(view: VueWrapper): Event {
    const event = new Event('close-auto-focus', { cancelable: true });
    view.get('[data-menu]').element.dispatchEvent(event);

    return event;
}

describe('NavUser menu', () => {
    afterEach(() => {
        wrapper?.unmount();
        wrapper = null;
        useCookieSettingsDialog().close();
        useShortcutHelp().close();
        vi.unstubAllGlobals();
        document.body.innerHTML = '';
    });

    it('holds the cookie settings, the shortcut help and the version on a phone', async () => {
        const view = await mountMenu(true);

        expect(view.get('[data-test=cookie-settings-item]').text()).toContain(
            'Cookie settings',
        );
        expect(view.get('[data-test=shortcut-help-item]').text()).toContain(
            'Keyboard shortcuts',
        );
        expect(view.get('[data-test=admin-instance-version]').text()).toContain(
            'Version 0.41.2',
        );
    });

    it('holds none of them on a desktop, where the sidebar footer has them', async () => {
        const view = await mountMenu(false);

        expect(view.find('[data-test=cookie-settings-item]').exists()).toBe(
            false,
        );
        expect(view.find('[data-test=shortcut-help-item]').exists()).toBe(
            false,
        );
        expect(view.find('[data-test=admin-instance-version]').exists()).toBe(
            false,
        );
    });

    it.each([
        ['cookie-settings-item', () => useCookieSettingsDialog().isOpen.value],
        ['shortcut-help-item', () => useShortcutHelp().isOpen.value],
    ])(
        'opens the dialog of %s only once the menu has closed, and keeps the focus from going back to the trigger',
        async (item, dialogIsOpen) => {
            const view = await mountMenu(true);

            await view.get(`[data-test=${item}]`).trigger('click');
            expect(dialogIsOpen()).toBe(false);

            const closed = finishClosing(view);
            expect(dialogIsOpen()).toBe(true);
            expect(closed.defaultPrevented).toBe(true);
        },
    );

    it('leaves the focus to the menu when no dialog is waiting', async () => {
        const view = await mountMenu(true);

        expect(finishClosing(view).defaultPrevented).toBe(false);
    });
});
