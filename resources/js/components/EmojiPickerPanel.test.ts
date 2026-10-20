// @vitest-environment jsdom
import { flushPromises, mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import EmojiPickerPanel from './EmojiPickerPanel.vue';

/**
 * The picker keeps its recents in IndexedDB, which jsdom does not have. The
 * stand-ins below only have to let the package load; its storage promises
 * never settle, and the emoji grid renders without them. Hoisted, because the
 * package opens the database while it is imported — and imported statically
 * (#563): a dynamic import inside the test counted the package's whole load
 * against the 5-second test timeout and timed out on a busy CI runner.
 */
vi.hoisted(() => {
    const scope = globalThis as unknown as Record<string, unknown>;

    for (const name of [
        'IDBRequest',
        'IDBTransaction',
        'IDBDatabase',
        'IDBObjectStore',
        'IDBIndex',
        'IDBCursor',
    ]) {
        scope[name] = class {};
    }

    scope.indexedDB = {
        open: () =>
            Object.assign(new (scope.IDBRequest as new () => object)(), {
                addEventListener() {},
                removeEventListener() {},
            }),
    };
});

/**
 * #110: the real `vue3-emoji-picker`, mounted. What the status field relies on
 * is the `select` payload carrying the native character in `i`; a major
 * upgrade of the package that renames it fails here, not in somebody's
 * browser.
 */
describe('EmojiPickerPanel', () => {
    it('renders the picker in the requested theme and emits the native character of a click', async () => {
        const wrapper = mount(EmojiPickerPanel, {
            props: { theme: 'dark' },
            attachTo: document.body,
        });
        await flushPromises();

        const picker = wrapper.get('.v3-emoji-picker');
        expect(picker.classes()).toContain('v3-color-theme-dark');

        await wrapper.get('.v3-emojis button').trigger('click');

        expect(wrapper.emitted('select')?.[0]?.[0]).toMatchObject({
            i: '😀',
        });

        wrapper.unmount();
    });
});
