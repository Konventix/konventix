// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { afterEach, describe, expect, it } from 'vitest';
import { t } from '../lib/i18n';
import type { CrewMember } from '../lib/nameTag';
import NameTagSheet from './NameTagSheet.vue';

/**
 * The name tag sheet with remembered names (#671): pick or forget them, filter
 * them with the crew, and never remember a scanner's burst.
 */
const kim: CrewMember = { user_id: 'u-kim', display_name: 'Kim Kraft' };

function mountSheet(savedNames: string[] = []) {
    return mount(NameTagSheet, {
        attachTo: document.body,
        props: { crew: [kim], savedNames, current: null, required: false },
        global: { mocks: { $t: t } },
    });
}

let timestamp = 1000;

function press(target: Element, key: string, gap: number): KeyboardEvent {
    timestamp += gap;
    const event = new KeyboardEvent('keydown', {
        key,
        bubbles: true,
        cancelable: true,
    });
    Object.defineProperty(event, 'timeStamp', { value: timestamp });
    target.dispatchEvent(event);

    return event;
}

/** What a person does: a key, a pause, the character in the field. */
function typeSlowly(input: HTMLInputElement, text: string): void {
    for (const char of text) {
        press(input, char, 400);
        input.value += char;
        input.dispatchEvent(new Event('input'));
    }
}

afterEach(() => {
    document.body.innerHTML = '';
});

describe('NameTagSheet saved names', () => {
    it('lists them under the crew, tappable, and picks one as a free-text tag', async () => {
        const wrapper = mountSheet(['Guest One', 'Guest Two']);
        const rows = wrapper.findAll('[data-test="saved-name"]');

        expect(rows.map((row) => row.text())).toEqual([
            'Guest One',
            'Guest Two',
        ]);

        await rows[1].trigger('click');
        await wrapper.get('.btn.primary').trigger('click');

        expect(wrapper.emitted('confirm')).toEqual([
            [{ user_id: null, label: 'Guest Two' }, true],
        ]);
        wrapper.unmount();
    });

    it('shows no section without saved names, and the filter applies to them', async () => {
        const empty = mountSheet();
        expect(empty.find('[data-test="saved-names"]').exists()).toBe(false);
        empty.unmount();

        const wrapper = mountSheet(['Zoë Zander', 'Adam Aal']);
        await wrapper.get('input[type="search"]').setValue('zoe');

        expect(
            wrapper.findAll('[data-test="saved-name"]').map((r) => r.text()),
        ).toEqual(['Zoë Zander']);
        wrapper.unmount();
    });

    it('gives every row a large target and every forget button a name', () => {
        const wrapper = mountSheet(['Guest']);
        const forget = wrapper.get('[data-test="forget-name"]');

        expect(forget.attributes('aria-label')).toBe('Forget Guest');
        expect(forget.element.tagName).toBe('BUTTON');
        wrapper.unmount();
    });

    it('forgets a name at once, without a confirmation and without confirming a tag', async () => {
        const wrapper = mountSheet(['Guest']);

        await wrapper.get('[data-test="forget-name"]').trigger('click');

        expect(wrapper.emitted('remove')).toEqual([['Guest']]);
        expect(wrapper.emitted('confirm')).toBeUndefined();
        wrapper.unmount();
    });

    it('deselects a picked name that is forgotten', async () => {
        const wrapper = mountSheet(['Guest']);

        await wrapper.get('[data-test="saved-name"]').trigger('click');
        await wrapper.get('[data-test="forget-name"]').trigger('click');

        expect(
            wrapper.get('.btn.primary').attributes('disabled'),
        ).toBeDefined();
        wrapper.unmount();
    });

    it('does not ask to remember a crew member', async () => {
        const wrapper = mountSheet(['Guest']);

        await wrapper.get('.list .row').trigger('click');
        await wrapper.get('.btn.primary').trigger('click');

        expect(wrapper.emitted('confirm')).toEqual([
            [{ user_id: 'u-kim', label: 'Kim Kraft' }, false],
        ]);
        wrapper.unmount();
    });
});

describe('NameTagSheet typed names and the scanner', () => {
    it('asks to remember a name typed by hand, only when Confirm is pressed', async () => {
        const wrapper = mountSheet();

        await wrapper.get('.row.else').trigger('click');
        const input = wrapper.get('input:not([type="search"])')
            .element as HTMLInputElement;
        typeSlowly(input, 'Guest');
        await wrapper.vm.$nextTick();

        expect(wrapper.emitted('confirm')).toBeUndefined();

        await wrapper.get('.btn.primary').trigger('click');

        expect(wrapper.emitted('confirm')).toEqual([
            [{ user_id: null, label: 'Guest' }, true],
        ]);
        wrapper.unmount();
    });

    it('puts a scanned code back when its Enter arrives, so nothing is confirmed from it', async () => {
        const wrapper = mountSheet();

        await wrapper.get('.row.else').trigger('click');
        const input = wrapper.get('input:not([type="search"])')
            .element as HTMLInputElement;

        for (const char of 'ABCDEFGH') {
            press(input, char, 5);
            input.value += char;
            input.dispatchEvent(new Event('input'));
        }

        const enter = press(input, 'Enter', 5);
        await wrapper.vm.$nextTick();

        expect(enter.defaultPrevented).toBe(true);
        expect(input.value).toBe('');
        expect(
            wrapper.get('.btn.primary').attributes('disabled'),
        ).toBeDefined();
        wrapper.unmount();
    });

    it('does not remember a burst that no Enter ended, though it still applies as typed', async () => {
        const wrapper = mountSheet();

        await wrapper.get('.row.else').trigger('click');
        const input = wrapper.get('input:not([type="search"])')
            .element as HTMLInputElement;

        for (const char of 'ABCDEFGH') {
            press(input, char, 5);
            input.value += char;
            input.dispatchEvent(new Event('input'));
        }

        await wrapper.vm.$nextTick();
        await wrapper.get('.btn.primary').trigger('click');

        expect(wrapper.emitted('confirm')).toEqual([
            [{ user_id: null, label: 'ABCDEFGH' }, false],
        ]);
        wrapper.unmount();
    });

    it('remembers a name again once the field was emptied and retyped by hand', async () => {
        const wrapper = mountSheet();

        await wrapper.get('.row.else').trigger('click');
        const input = wrapper.get('input:not([type="search"])')
            .element as HTMLInputElement;

        for (const char of 'ABCDEFGH') {
            press(input, char, 5);
            input.value += char;
            input.dispatchEvent(new Event('input'));
        }

        await wrapper.vm.$nextTick();
        await wrapper.get('input:not([type="search"])').setValue('');
        typeSlowly(input, 'Kim');
        await wrapper.vm.$nextTick();
        await wrapper.get('.btn.primary').trigger('click');

        expect(wrapper.emitted('confirm')).toEqual([
            [{ user_id: null, label: 'Kim' }, true],
        ]);
        wrapper.unmount();
    });
});
