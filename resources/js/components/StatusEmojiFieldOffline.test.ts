// @vitest-environment jsdom
import { flushPromises, mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import StatusEmojiField from './StatusEmojiField.vue';

/**
 * #110: the picker lives in its own chunk. When that chunk cannot be fetched
 * the popover says so in words, and the field itself keeps working.
 */
vi.mock('./EmojiPickerPanel.vue', () => {
    throw new Error('Failed to fetch dynamically imported module');
});

describe('StatusEmojiField without the picker chunk', () => {
    it('shows a message in the popover and keeps the field usable', async () => {
        const wrapper = mount(StatusEmojiField, {
            props: { name: 'statusEmoji', defaultValue: '🎮' },
            attachTo: document.body,
            global: { mocks: { $t: (key: string) => key } },
        });

        await wrapper
            .get('button[aria-label="Choose status emoji"]')
            .trigger('click');
        await flushPromises();

        const alert = document.body.querySelector('[role="alert"]');
        expect(alert?.textContent).toContain(
            'The emoji picker could not be loaded.',
        );

        // The value survives and can still be cleared.
        await wrapper
            .get('button[aria-label="Clear status emoji"]')
            .trigger('click');
        expect((wrapper.get('input').element as HTMLInputElement).value).toBe(
            '',
        );

        wrapper.unmount();
    });
});
