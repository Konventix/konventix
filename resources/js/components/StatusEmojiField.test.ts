// @vitest-environment jsdom
import { flushPromises, mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import { defineComponent, h } from 'vue';
import StatusEmojiField from './StatusEmojiField.vue';

/**
 * #110: the control that replaced the typed status-emoji input. The picker
 * package is swapped for a stub that emits what the real one emits (the
 * `select` payload with the native character in `i`); `EmojiPickerPanel`'s own
 * test below runs the real package.
 */
vi.mock('./EmojiPickerPanel.vue', () => ({
    __esModule: true,
    default: defineComponent({
        emits: ['select'],
        setup:
            (_props, { emit }) =>
            () =>
                h('div', { 'data-testid': 'picker' }, [
                    h(
                        'button',
                        {
                            type: 'button',
                            'data-testid': 'pick-rocket',
                            onClick: () => emit('select', { i: '🚀' }),
                        },
                        'rocket',
                    ),
                    h(
                        'button',
                        {
                            type: 'button',
                            'data-testid': 'pick-junk',
                            onClick: () => emit('select', { i: 'ab' }),
                        },
                        'junk',
                    ),
                ]),
    }),
}));

function mountField(defaultValue = '') {
    return mount(StatusEmojiField, {
        props: { name: 'statusEmoji', defaultValue },
        attrs: { id: 'statusEmoji', 'aria-invalid': 'true' },
        attachTo: document.body,
        global: { mocks: { $t: (key: string) => key } },
    });
}

describe('StatusEmojiField', () => {
    it('submits the value under its name and passes the field wiring to the input', () => {
        const wrapper = mountField('🎮');
        const input = wrapper.get('input');

        expect(input.attributes('name')).toBe('statusEmoji');
        expect(input.attributes('id')).toBe('statusEmoji');
        expect(input.attributes('aria-invalid')).toBe('true');
        expect(input.attributes('readonly')).toBeDefined();
        expect((input.element as HTMLInputElement).value).toBe('🎮');

        wrapper.unmount();
    });

    it('takes a pick from the picker and closes it', async () => {
        const wrapper = mountField();

        await wrapper
            .get('button[aria-label="Choose status emoji"]')
            .trigger('click');
        await flushPromises();

        const rocket = document.body.querySelector<HTMLElement>(
            '[data-testid="pick-rocket"]',
        );
        expect(rocket).not.toBeNull();

        rocket!.click();
        await flushPromises();

        expect((wrapper.get('input').element as HTMLInputElement).value).toBe(
            '🚀',
        );
        expect(
            document.body.querySelector('[data-testid="picker"]'),
        ).toBeNull();

        wrapper.unmount();
    });

    it('ignores a pick the server would refuse', async () => {
        const wrapper = mountField('🎮');

        await wrapper
            .get('button[aria-label="Choose status emoji"]')
            .trigger('click');
        await flushPromises();
        document.body
            .querySelector<HTMLElement>('[data-testid="pick-junk"]')!
            .click();
        await flushPromises();

        expect((wrapper.get('input').element as HTMLInputElement).value).toBe(
            '🎮',
        );

        wrapper.unmount();
    });

    it('clears the value, and offers the clear button only while there is one', async () => {
        const wrapper = mountField('🎮');

        await wrapper
            .get('button[aria-label="Clear status emoji"]')
            .trigger('click');

        expect((wrapper.get('input').element as HTMLInputElement).value).toBe(
            '',
        );
        expect(
            wrapper.find('button[aria-label="Clear status emoji"]').exists(),
        ).toBe(false);

        wrapper.unmount();
    });
});
