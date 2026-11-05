// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { afterEach, describe, expect, it } from 'vitest';
import { t } from '../lib/i18n';
import LockScreen from './LockScreen.vue';

/**
 * The PIN lock screen (#657): a numeric pad for fingers, number keys for a
 * keyboard, focus kept inside, and a scanner's burst of keys thrown away.
 */
function mountScreen(
    props: Partial<{ busy: boolean; waitSeconds: number; wrong: boolean }> = {},
) {
    return mount(LockScreen, {
        attachTo: document.body,
        props: { busy: false, waitSeconds: 0, wrong: false, ...props },
        global: { mocks: { $t: t } },
    });
}

let timestamp = 1000;

function press(key: string, gap = 500): KeyboardEvent {
    timestamp += gap;

    const event = new KeyboardEvent('keydown', {
        key,
        bubbles: true,
        cancelable: true,
    });
    Object.defineProperty(event, 'timeStamp', { value: timestamp });
    document.dispatchEvent(event);

    return event;
}

afterEach(() => {
    document.body.innerHTML = '';
});

describe('LockScreen', () => {
    it('is a modal dialog with focus inside and does not claim more than it is', () => {
        const wrapper = mountScreen();
        const dialog = wrapper.get('[data-test="lock-screen"]');

        expect(dialog.attributes('role')).toBe('dialog');
        expect(dialog.attributes('aria-modal')).toBe('true');
        expect(document.activeElement).toBe(dialog.element);
        expect(wrapper.text()).toContain('Forgotten the PIN?');
        expect(wrapper.text()).not.toMatch(/secure|encrypt/i);
        wrapper.unmount();
    });

    it('takes digits from the pad, offers no submit before four, and submits the PIN once', async () => {
        const wrapper = mountScreen();
        const submit = wrapper.get('[data-test="lock-submit"]');

        for (const key of ['4', '7', '1']) {
            await wrapper.get(`[data-test="lock-key-${key}"]`).trigger('click');
        }

        expect(submit.attributes('disabled')).toBeDefined();

        await wrapper.get('[data-test="lock-key-1"]').trigger('click');
        expect(submit.attributes('disabled')).toBeUndefined();

        await submit.trigger('click');

        expect(wrapper.emitted('submit')).toEqual([['4711']]);
        // The entry is gone from the screen at once.
        expect(wrapper.findAll('.dot.filled')).toHaveLength(0);
        wrapper.unmount();
    });

    it('takes the number keys, Backspace and Enter from a keyboard', async () => {
        const wrapper = mountScreen();

        for (const key of ['1', '2', '3', '9', 'Backspace', '4']) {
            press(key);
        }

        press('Enter');

        expect(wrapper.emitted('submit')).toEqual([['1234']]);
        wrapper.unmount();
    });

    it('caps the PIN at eight digits', async () => {
        const wrapper = mountScreen();

        for (const key of '1234567890') {
            press(key);
        }

        press('Enter');

        expect(wrapper.emitted('submit')).toEqual([['12345678']]);
        wrapper.unmount();
    });

    it('throws away a hardware scanner burst instead of taking it as a PIN', async () => {
        const wrapper = mountScreen();

        // 24 characters 5 ms apart and an Enter: a scanned ticket, not a person.
        for (const key of 'KVX1ab12cd34ef56gh78ij90') {
            press(key, 5);
        }

        press('Enter', 5);

        expect(wrapper.emitted('submit')).toBeUndefined();
        expect(wrapper.findAll('.dot.filled')).toHaveLength(0);
        wrapper.unmount();
    });

    it('swallows every key so nothing reaches the screen behind it', () => {
        const wrapper = mountScreen();
        const seen: string[] = [];
        const behind = (event: KeyboardEvent) => seen.push(event.key);
        document.body.addEventListener('keydown', behind);

        const event = press('x');
        press('Escape');

        expect(event.defaultPrevented).toBe(true);
        expect(seen).toEqual([]);
        document.body.removeEventListener('keydown', behind);
        wrapper.unmount();
    });

    it('keeps Tab inside the dialog', () => {
        const wrapper = mountScreen();
        const buttons = wrapper.findAll('button:not([disabled])');
        (buttons[buttons.length - 1].element as HTMLElement).focus();

        const event = press('Tab');

        expect(event.defaultPrevented).toBe(true);
        expect(document.activeElement).toBe(buttons[0].element);
        wrapper.unmount();
    });

    it('shows a wrong PIN and the wait, and rests the pad during the wait', () => {
        const wrong = mountScreen({ wrong: true });
        expect(wrong.get('[data-test="lock-wrong"]').text()).toContain(
            'Wrong PIN',
        );
        wrong.unmount();

        const waiting = mountScreen({ waitSeconds: 27, wrong: true });
        expect(waiting.get('[data-test="lock-wait"]').text()).toContain(
            '27 seconds',
        );
        expect(
            waiting.get('[data-test="lock-key-5"]').attributes('disabled'),
        ).toBeDefined();
        press('5');
        expect(waiting.findAll('.dot.filled')).toHaveLength(0);
        waiting.unmount();
    });

    it('rests while a check is running', () => {
        const wrapper = mountScreen({ busy: true });

        expect(
            wrapper.get('[data-test="lock-key-5"]').attributes('disabled'),
        ).toBeDefined();
        expect(
            wrapper.get('[data-test="lock-submit"]').attributes('disabled'),
        ).toBeDefined();
        wrapper.unmount();
    });
});
