// @vitest-environment jsdom
import { flushPromises, mount } from '@vue/test-utils';
import type { VueWrapper } from '@vue/test-utils';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, h, reactive } from 'vue';
import KeyboardShortcutsDialog from '@/components/admin/KeyboardShortcutsDialog.vue';
import { useShortcutHelp } from '@/composables/useShortcutHelp';

const page = reactive({
    props: {
        admin: {
            shortcuts: true,
            navigation: [
                { label: 'Events', url: '/admin/events', shortcut: 'e' },
                { label: 'Orders', url: '/admin/orders', shortcut: 'o' },
                { label: 'Brands', url: '/admin/brands', shortcut: null },
            ],
        },
    },
});

vi.mock('@inertiajs/vue3', () => ({
    Link: defineComponent({
        inheritAttrs: false,
        render() {
            const href = this.$attrs.href as { url: string } | string;

            return h(
                'a',
                { href: typeof href === 'string' ? href : href.url },
                this.$slots.default?.(),
            );
        },
    }),
    usePage: () => page,
}));

vi.mock('@/routes/profile', () => ({
    edit: () => ({ url: '/settings/profile', method: 'get' }),
}));

let wrapper: VueWrapper | null = null;

async function show() {
    useShortcutHelp().open();
    wrapper = mount(KeyboardShortcutsDialog, {
        attachTo: document.body,
        global: { mocks: { $t: (key: string) => key } },
    });
    await flushPromises();
}

const q = (selector: string) =>
    document.body.querySelector<HTMLElement>(selector);

beforeEach(() => {
    page.props.admin.shortcuts = true;
});

afterEach(() => {
    wrapper?.unmount();
    wrapper = null;
    useShortcutHelp().close();
    document.body.innerHTML = '';
});

describe('KeyboardShortcutsDialog', () => {
    it('lists the areas the person can open, with their letters, and nothing else', async () => {
        await show();

        const areas = q('[data-test=shortcut-help-areas]')!.textContent!;

        expect(areas).toContain('Events');
        expect(areas).toContain('Orders');
        expect(areas).not.toContain('Brands');
        expect(q('[data-test=shortcut-help]')!.textContent).toContain('?');
    });

    it('lists only the modifier shortcuts, and says how to switch back, when plain keys are off', async () => {
        page.props.admin.shortcuts = false;
        await show();

        const text = q('[data-test=shortcut-help]')!.textContent!;

        expect(q('[data-test=shortcut-help-areas]')).toBeNull();
        expect(text).toContain('Search everything');
        expect(text).not.toContain('Show this list');
        expect(
            q('[data-test=shortcut-help-off]')!
                .querySelector('a')!
                .getAttribute('href'),
        ).toBe('/settings/profile');
    });
});
