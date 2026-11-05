// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, h, ref } from 'vue';
import { useConsoleShortcuts } from '@/composables/useConsoleShortcuts';
import { useSearchPalette } from '@/composables/useSearchPalette';
import { usePlanShortcuts } from './usePlanShortcuts';
import type { PlanStore } from './usePlanStore';

const visit = vi.fn();

vi.mock('@inertiajs/vue3', () => ({
    router: {
        visit: (...args: unknown[]) => visit(...args),
        on: () => () => {},
    },
    usePage: () => ({
        props: {
            admin: {
                shortcuts: true,
                navigation: [
                    {
                        module: 'staffing',
                        group: 'staffing',
                        label: 'Staffing',
                        labelSource: 'Staffing',
                        url: '/admin/staffing',
                        icon: null,
                        order: 1,
                        external: false,
                        badge: null,
                        shortcut: 's',
                    },
                ],
            },
        },
    }),
}));

/**
 * The seat plan editor has plain keys of its own (v, s, l, t, d, r, space), and
 * the console's shortcuts (#677) must neither take any of them nor fire beside
 * them. The real editor composable and the real console layer, side by side.
 */
function mountEditorInConsole() {
    const tool = ref('select');
    const formRow = vi.fn();
    const store = {
        tool,
        selection: ref([]),
        clearSelection: vi.fn(),
        undo: vi.fn(),
        redo: vi.fn(),
    } as unknown as PlanStore;

    const wrapper = mount(
        defineComponent({
            setup() {
                useConsoleShortcuts();
                usePlanShortcuts({
                    store,
                    save: vi.fn(),
                    deleteSelection: vi.fn(),
                    formRow,
                });

                return () => h('div', { tabindex: 0 });
            },
        }),
        { attachTo: document.body },
    );

    return { wrapper, tool, formRow };
}

function press(key: string, init: KeyboardEventInit = {}) {
    const event = new KeyboardEvent('keydown', {
        key,
        bubbles: true,
        cancelable: true,
        ...init,
    });

    document.body.dispatchEvent(event);

    return event;
}

afterEach(() => {
    visit.mockReset();
    useSearchPalette().close();
    document.body.innerHTML = '';
});

describe('the seat plan editor beside the console shortcuts', () => {
    it('keeps all of its keys', () => {
        const { wrapper, tool, formRow } = mountEditorInConsole();

        for (const [key, expected] of [
            ['v', 'select'],
            ['s', 'place'],
            ['l', 'annotation'],
            ['t', 'station'],
            ['d', 'delete'],
        ] as const) {
            const event = press(key);

            expect(tool.value).toBe(expected);
            // Nothing of the console's swallowed the key either.
            expect(event.defaultPrevented).toBe(false);
        }

        press('r');
        expect(formRow).toHaveBeenCalledOnce();

        press(' ');
        expect(tool.value).toBe('pan');
        document.body.dispatchEvent(new KeyboardEvent('keyup', { key: ' ' }));

        expect(useSearchPalette().isOpen.value).toBe(false);
        wrapper.unmount();
    });

    it('g s does not leave the editor, nor switch its tool beyond the plain s', () => {
        const { wrapper, tool } = mountEditorInConsole();

        press('g');
        press('s');

        // The editor read the second key as its own "place" tool; the console did not go anywhere.
        expect(tool.value).toBe('place');
        expect(visit).not.toHaveBeenCalled();
        wrapper.unmount();
    });

    it('still opens the palette with Ctrl+K', () => {
        const { wrapper } = mountEditorInConsole();

        press('k', { ctrlKey: true });

        expect(useSearchPalette().isOpen.value).toBe(true);
        wrapper.unmount();
    });

    it('gives the console its keys back once the editor is closed', () => {
        const { wrapper } = mountEditorInConsole();

        wrapper.unmount();

        const shell = mount(
            defineComponent({
                setup() {
                    useConsoleShortcuts();

                    return () => h('div');
                },
            }),
            { attachTo: document.body },
        );

        press('g');
        press('s');

        expect(visit).toHaveBeenCalledExactlyOnceWith('/admin/staffing');
        shell.unmount();
    });
});
