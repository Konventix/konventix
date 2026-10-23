// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';
import EventHeroEditor from './EventHeroEditor.vue';

/**
 * The `event-hero` editor: the event from the composer's shared context and
 * the "Show capacity bar" switch (D-EVT-16). A block stored before the switch
 * has no `showCapacity` key, and reads as off.
 */
type Data = Konventix.Event.Data.Blocks.EventHeroBlockData;

function mountEditor(
    modelValue: Partial<Data>,
    errors: Record<string, string> = {},
) {
    return mount(EventHeroEditor, {
        props: {
            modelValue: modelValue as Data,
            errors,
            context: {
                brandId: 'brand',
                media: [],
                events: [
                    { id: 'e1', name: 'Wintercon', brandId: 'brand' },
                    { id: 'e2', name: 'Summercon', brandId: 'brand' },
                ],
                options: {},
            },
        },
        global: { mocks: { $t: (key: string) => key } },
    });
}

const checkbox = (wrapper: ReturnType<typeof mountEditor>) =>
    wrapper.get<HTMLInputElement>('[data-test="show-capacity"]');

describe('EventHeroEditor', () => {
    it('offers the capacity switch off for a new block', () => {
        const wrapper = mountEditor({ eventId: '', showCapacity: false });

        expect(checkbox(wrapper).element.checked).toBe(false);
        expect(wrapper.text()).toContain('Show capacity bar');
    });

    it('reads a block stored before the switch as off', () => {
        const wrapper = mountEditor({ eventId: 'e1' });

        expect(checkbox(wrapper).element.checked).toBe(false);
    });

    it('shows a block with the switch on as ticked', () => {
        const wrapper = mountEditor({ eventId: 'e1', showCapacity: true });

        expect(checkbox(wrapper).element.checked).toBe(true);
    });

    it('explains how seats are counted, linked to the checkbox', () => {
        const wrapper = mountEditor({ eventId: 'e1', showCapacity: false });
        const hintId = checkbox(wrapper).attributes('aria-describedby');
        const hint = wrapper.get(`#${hintId}`);

        expect(hint.text()).toContain('counted like in the Ticket sales block');
    });

    it('emits the whole payload with the switch turned on, keeping the event', async () => {
        const wrapper = mountEditor({ eventId: 'e1', showCapacity: false });

        await checkbox(wrapper).setValue(true);

        expect(wrapper.emitted('update:modelValue')).toEqual([
            [{ eventId: 'e1', showCapacity: true }],
        ]);
    });

    it('emits the switch off again', async () => {
        const wrapper = mountEditor({ eventId: 'e1', showCapacity: true });

        await checkbox(wrapper).setValue(false);

        expect(wrapper.emitted('update:modelValue')).toEqual([
            [{ eventId: 'e1', showCapacity: false }],
        ]);
    });

    it('keeps the switch when another event is chosen', async () => {
        const wrapper = mountEditor({ eventId: 'e1', showCapacity: true });

        await wrapper.get('select').setValue('e2');

        expect(wrapper.emitted('update:modelValue')).toEqual([
            [{ eventId: 'e2', showCapacity: true }],
        ]);
    });

    it('shows the server error of the switch', () => {
        const wrapper = mountEditor(
            { eventId: 'e1', showCapacity: false },
            { showCapacity: 'The show capacity field must be true or false.' },
        );

        expect(wrapper.text()).toContain('must be true or false');
    });
});
