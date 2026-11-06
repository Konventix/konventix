// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import type { VueWrapper } from '@vue/test-utils';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, h, nextTick, reactive } from 'vue';
import { useConsoleShortcuts } from '@/composables/useConsoleShortcuts';
import { suppressConsoleShortcuts } from '@/composables/useConsoleShortcutSuppression';
import { useSearchPalette } from '@/composables/useSearchPalette';
import { useShortcutHelp } from '@/composables/useShortcutHelp';

const visit = vi.fn();

const page = reactive({
    props: {
        admin: {
            operatorName: 'SXLAN',
            dashboardUrl: '/admin',
            instance: null,
            shortcuts: true as boolean | undefined,
            navigation: [
                {
                    module: 'platform',
                    group: 'platform',
                    label: 'Dashboard',
                    labelSource: 'Dashboard',
                    url: '/admin',
                    icon: null,
                    order: 0,
                    external: false,
                    badge: null,
                    shortcut: 'd',
                },
                {
                    module: 'event',
                    group: 'event',
                    label: 'Events',
                    labelSource: 'Events',
                    url: '/admin/events',
                    icon: null,
                    order: 1,
                    external: false,
                    badge: null,
                    shortcut: 'e',
                },
                {
                    module: 'platform',
                    group: 'platform',
                    label: 'Queues',
                    labelSource: 'Queues',
                    url: '/horizon',
                    icon: null,
                    order: 2,
                    external: true,
                    badge: null,
                    shortcut: 'q',
                },
                {
                    module: 'platform',
                    group: 'platform',
                    label: 'Brands',
                    labelSource: 'Brands',
                    url: '/admin/brands',
                    icon: null,
                    order: 3,
                    external: false,
                    badge: null,
                    shortcut: null,
                },
            ],
        },
    },
});

vi.mock('@inertiajs/vue3', () => ({
    router: {
        visit: (...args: unknown[]) => visit(...args),
        on: () => () => {},
    },
    usePage: () => page,
}));

const Shell = defineComponent({
    setup() {
        useConsoleShortcuts();

        return () =>
            h('div', [
                h('input', {
                    'data-console-search-field': '',
                    'data-test': 'field',
                }),
                h('input', { 'data-test': 'other' }),
            ]);
    },
});

let wrapper: VueWrapper | null = null;

function mountShell(component = Shell) {
    wrapper = mount(component, { attachTo: document.body });

    return wrapper;
}

function press(
    key: string,
    init: KeyboardEventInit = {},
    target: Element = document.body,
) {
    const event = new KeyboardEvent('keydown', {
        key,
        bubbles: true,
        cancelable: true,
        ...init,
    });

    target.dispatchEvent(event);

    return event;
}

/** jsdom has no layout: say whether the sidebar field is on screen. */
function fieldOnScreen(visible: boolean) {
    const field = document.querySelector<HTMLElement>(
        '[data-console-search-field]',
    )!;

    field.getClientRects = () =>
        (visible ? [{}] : []) as unknown as DOMRectList;
}

beforeEach(() => {
    visit.mockReset();
    page.props.admin.shortcuts = true;
    useSearchPalette().close();
    useShortcutHelp().close();
});

afterEach(() => {
    wrapper?.unmount();
    wrapper = null;
    document.body.innerHTML = '';
});

describe('useConsoleShortcuts', () => {
    it('g then e visits the page with an Inertia visit, so nothing reloads', () => {
        mountShell();

        press('g');
        press('e');

        expect(visit).toHaveBeenCalledExactlyOnceWith('/admin/events');
    });

    it('sends an entry that is not an Inertia page to the browser instead', () => {
        const assign = vi.fn();
        vi.stubGlobal('location', { ...window.location, assign });
        mountShell();

        press('g');
        press('q');

        expect(assign).toHaveBeenCalledExactlyOnceWith('/horizon');
        expect(visit).not.toHaveBeenCalled();
        vi.unstubAllGlobals();
    });

    it('has no key for an entry the server did not hand over or one without a letter', () => {
        mountShell();

        press('g');
        press('o');
        press('g');
        press('b');

        expect(visit).not.toHaveBeenCalled();
    });

    it('Ctrl+K opens the palette', () => {
        mountShell();

        press('k', { ctrlKey: true });

        expect(useSearchPalette().isOpen.value).toBe(true);
    });

    it('? opens the list of shortcuts', () => {
        mountShell();

        press('?', { shiftKey: true });

        expect(useShortcutHelp().isOpen.value).toBe(true);
    });

    it('/ and s put focus in the sidebar field', () => {
        const shell = mountShell();
        fieldOnScreen(true);
        const field = shell.get('[data-test="field"]').element;

        const slash = press('/', { shiftKey: true });

        expect(document.activeElement).toBe(field);
        expect(slash.defaultPrevented).toBe(true);
        expect(useSearchPalette().isOpen.value).toBe(false);

        (field as HTMLElement).blur();
        press('s');

        expect(document.activeElement).toBe(field);
    });

    it('does not type the key into the field it focuses', () => {
        const shell = mountShell();
        fieldOnScreen(true);

        const event = press('s');

        // Prevented, so the character is not inserted into the field that just got focus.
        expect(event.defaultPrevented).toBe(true);
        expect(
            (shell.get('[data-test="field"]').element as HTMLInputElement)
                .value,
        ).toBe('');
    });

    it('opens the palette instead when the field is not on screen (collapsed sidebar, phone)', () => {
        mountShell();
        fieldOnScreen(false);

        press('/');

        expect(useSearchPalette().isOpen.value).toBe(true);
    });

    it('opens the palette when there is no field at all', () => {
        mountShell(
            defineComponent({
                setup() {
                    useConsoleShortcuts();

                    return () => h('div');
                },
            }),
        );

        press('s');

        expect(useSearchPalette().isOpen.value).toBe(true);
    });

    it('is silent when typing in another field', () => {
        const shell = mountShell();
        fieldOnScreen(true);
        const other = shell.get('[data-test="other"]').element;

        for (const key of ['/', 's', '?', 'g']) {
            press(key, {}, other);
        }

        press('e', {}, other);

        expect(useShortcutHelp().isOpen.value).toBe(false);
        expect(document.activeElement).not.toBe(
            shell.get('[data-test="field"]').element,
        );
        expect(visit).not.toHaveBeenCalled();
    });

    it('goes quiet when the account turns plain keys off, but keeps Ctrl+K', async () => {
        mountShell();
        page.props.admin.shortcuts = false;
        await nextTick();

        press('?');
        press('g');
        press('e');
        press('k', { ctrlKey: true });

        expect(visit).not.toHaveBeenCalled();
        expect(useShortcutHelp().isOpen.value).toBe(false);
        expect(useSearchPalette().isOpen.value).toBe(true);
    });

    it('reads an account without a stored value as on', () => {
        page.props.admin.shortcuts = undefined;
        mountShell();

        press('g');
        press('d');

        expect(visit).toHaveBeenCalledWith('/admin');
    });

    it('stops listening when the shell goes away, as on a brand page', () => {
        const shell = mountShell();

        shell.unmount();
        wrapper = null;
        press('g');
        press('e');
        press('?');

        expect(visit).not.toHaveBeenCalled();
        expect(useShortcutHelp().isOpen.value).toBe(false);
    });

    it('stays silent while a page that owns its plain keys is open, and wakes up after', () => {
        mountShell();
        const editor = mount(
            defineComponent({
                setup() {
                    suppressConsoleShortcuts();

                    return () => h('div');
                },
            }),
        );

        press('g');
        press('e');
        press('s');
        press('k', { ctrlKey: true });

        expect(visit).not.toHaveBeenCalled();
        // Ctrl+K is not a plain key.
        expect(useSearchPalette().isOpen.value).toBe(true);

        editor.unmount();
        press('g');
        press('e');

        expect(visit).toHaveBeenCalledOnce();
    });

    it('keeps silent until the last of two such pages is gone', () => {
        mountShell();
        const owner = () =>
            mount(
                defineComponent({
                    setup() {
                        suppressConsoleShortcuts();

                        return () => h('div');
                    },
                }),
            );
        const first = owner();
        const second = owner();

        first.unmount();
        press('g');
        press('e');
        expect(visit).not.toHaveBeenCalled();

        second.unmount();
        press('g');
        press('e');
        expect(visit).toHaveBeenCalledOnce();
    });
});
