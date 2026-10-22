// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';
import PublicSeatplanEditor from './PublicSeatplanEditor.vue';

/**
 * The block editor's choices (D-RES-07) come through the editor-context hook,
 * so it fetches nothing: the events the page's brand has that have a published
 * plan, that event's plans, and the three switches. `options` may be absent.
 */
type Data = Konventix.Resources.Data.PublicSeatplanBlockData;
type Options = Konventix.Resources.Data.PublicSeatplanEditorOptionsData;

const stored: Data = {
    eventId: '',
    planId: '',
    showLegend: true,
    showStations: true,
    showAnnotations: true,
};

const events = [
    { id: 'e1', name: 'SXLan', brandId: 'b1' },
    { id: 'e2', name: 'Winter LAN', brandId: 'b1' },
    { id: 'e3', name: 'No plan yet', brandId: 'b1' },
];

const options: Options = {
    plans: [
        {
            id: 'p1',
            eventId: 'e1',
            name: 'Main hall',
            floorLabel: 'Ground floor',
            eventListed: true,
        },
        {
            id: 'p2',
            eventId: 'e1',
            name: 'Balcony',
            floorLabel: null,
            eventListed: true,
        },
        {
            id: 'p3',
            eventId: 'e2',
            name: 'Hall',
            floorLabel: null,
            eventListed: false,
        },
    ],
};

function mountEditor(
    modelValue: Data = stored,
    errors: Record<string, string> = {},
    withOptions = true,
) {
    return mount(PublicSeatplanEditor, {
        props: {
            modelValue,
            errors,
            context: { brandId: 'b1', media: [], events, options: {} },
            // The composer passes `options` only when the type contributed some.
            ...(withOptions ? { options } : {}),
        },
        global: {
            mocks: {
                $t: (key: string, replace: Record<string, string> = {}) =>
                    Object.entries(replace).reduce(
                        (text, [name, value]) =>
                            text.replace(`:${name}`, value),
                        key,
                    ),
            },
        },
    });
}

const optionTexts = (select: {
    findAll: (s: string) => { text: () => string }[];
}) => select.findAll('option').map((option) => option.text());

describe('PublicSeatplanEditor', () => {
    it('offers only the events that have a published plan', () => {
        const wrapper = mountEditor();
        const [eventSelect] = wrapper.findAll('select');

        expect(optionTexts(eventSelect)).toEqual([
            'Choose an event',
            'SXLan',
            'Winter LAN',
        ]);
    });

    it("offers the chosen event's plans, floor included, and nothing before an event is chosen", () => {
        const none = mountEditor();
        const chosen = mountEditor({ ...stored, eventId: 'e1' });

        expect(none.findAll('select')[1].attributes('disabled')).toBeDefined();
        expect(optionTexts(chosen.findAll('select')[1])).toEqual([
            'Choose a plan',
            'Main hall — Ground floor',
            'Balcony',
        ]);
    });

    it('starts the plan choice over when the event changes', async () => {
        const wrapper = mountEditor({ ...stored, eventId: 'e1', planId: 'p1' });
        const eventSelect = wrapper.findAll('select')[0];

        await eventSelect.setValue('e2');

        expect(wrapper.emitted('update:modelValue')?.at(-1)).toEqual([
            { ...stored, eventId: 'e2', planId: '' },
        ]);
    });

    it('stores the chosen plan and the three switches', async () => {
        const wrapper = mountEditor({ ...stored, eventId: 'e1' });

        await wrapper.findAll('select')[1].setValue('p2');
        expect(wrapper.emitted('update:modelValue')?.at(-1)).toEqual([
            { ...stored, eventId: 'e1', planId: 'p2' },
        ]);

        const boxes = wrapper.findAll('input[type="checkbox"]');
        expect(boxes).toHaveLength(3);

        await boxes[1].setValue(false);
        expect(wrapper.emitted('update:modelValue')?.at(-1)).toEqual([
            { ...stored, eventId: 'e1', showStations: false },
        ]);
    });

    it("says when the chosen plan's event is not publicly listed, because the block then shows nothing", () => {
        const unlisted = mountEditor({
            ...stored,
            eventId: 'e2',
            planId: 'p3',
        });
        const listed = mountEditor({ ...stored, eventId: 'e1', planId: 'p1' });

        expect(unlisted.text()).toContain(
            'This event is not publicly listed, so the block shows nothing.',
        );
        expect(listed.text()).not.toContain('not publicly listed');
    });

    it('keeps a stored plan that is no longer on offer visible as unknown', () => {
        const wrapper = mountEditor({
            ...stored,
            eventId: 'e1',
            planId: 'gone',
        });

        expect(optionTexts(wrapper.findAll('select')[1])).toContain(
            'Unknown or unpublished plan',
        );
    });

    it('copes with no options at all, as the composer passes none when the type contributed none', () => {
        const wrapper = mountEditor(stored, {}, false);

        expect(optionTexts(wrapper.findAll('select')[0])).toEqual([
            'Choose an event',
        ]);
        expect(wrapper.text()).toContain(
            'No event of this brand has a published seating plan yet.',
        );
    });

    it('shows the validation messages of the fields', () => {
        const wrapper = mountEditor(stored, {
            eventId: 'Choose an event.',
            planId: 'Choose a plan.',
        });

        expect(wrapper.text()).toContain('Choose an event.');
        expect(wrapper.text()).toContain('Choose a plan.');
    });
});
