// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';
import CompetitionCountdownEditor from './CompetitionCountdownEditor.vue';
import CompetitionListEditor from './CompetitionListEditor.vue';
import CompetitionParticipantsEditor from './CompetitionParticipantsEditor.vue';
import CompetitionPicker from './CompetitionPicker.vue';
import CompetitionWidgetEditor from './CompetitionWidgetEditor.vue';
import EventPicker from './EventPicker.vue';

/**
 * The editors of the four Competition blocks (D-CMP-46) take their choices
 * from the editor-context hook as the `options` prop — they fetch nothing —
 * and say, before the page goes live, why a block would show nothing.
 */
type Options = Konventix.Competition.Data.Blocks.CompetitionBlockOptionsData;

const options: Options = {
    events: [
        { id: 'e1', name: 'SXLan 2027', listed: true, competitions: 2 },
        { id: 'e2', name: 'Invite Only', listed: false, competitions: 1 },
    ],
    competitions: [
        {
            id: 'c1',
            name: 'Main Cup',
            eventId: 'e1',
            eventName: 'SXLan 2027',
            status: 'published',
            listed: true,
        },
        {
            id: 'c2',
            name: 'Secret Draft',
            eventId: 'e1',
            eventName: 'SXLan 2027',
            status: 'draft',
            listed: true,
        },
        {
            id: 'c3',
            name: 'Hidden Cup',
            eventId: 'e2',
            eventName: 'Invite Only',
            status: 'published',
            listed: false,
        },
    ],
};

const global = {
    stubs: {
        NativeSelect: {
            props: ['modelValue', 'id'],
            emits: ['update:modelValue'],
            template:
                '<select :id="id" :value="modelValue" @change="$emit(\'update:modelValue\', $event.target.value)"><slot /></select>',
        },
        InputError: {
            props: ['message'],
            template: '<p v-if="message" class="error">{{ message }}</p>',
        },
    },
    mocks: { $t: (key: string) => key },
};

const context = { brandId: 'b', media: [], events: [], options: {} };

describe('CompetitionPicker', () => {
    it("offers the brand's competitions with their event, from the options", () => {
        const wrapper = mount(CompetitionPicker, {
            props: { modelValue: '', options },
            global,
        });

        expect(
            wrapper.findAll('option').map((option) => option.text()),
        ).toEqual([
            'Choose a competition',
            'Main Cup · SXLan 2027',
            'Secret Draft · SXLan 2027',
            'Hidden Cup · Invite Only',
        ]);
        expect(wrapper.find('[role="status"]').exists()).toBe(false);
    });

    it('says a draft renders nothing, and an event that is not listed too', async () => {
        const wrapper = mount(CompetitionPicker, {
            props: { modelValue: 'c2', options },
            global,
        });

        expect(wrapper.get('[role="status"]').text()).toContain(
            'not published',
        );

        await wrapper.setProps({ modelValue: 'c3' });

        expect(wrapper.get('[role="status"]').text()).toContain(
            'not publicly listed',
        );
    });

    it('keeps a stored id the options no longer hold, as unknown', () => {
        const wrapper = mount(CompetitionPicker, {
            props: { modelValue: 'gone', options },
            global,
        });

        expect(
            wrapper.findAll('option').map((option) => option.text()),
        ).toContain('Unknown competition');
    });

    it('says the brand has no competitions where the hook offered none, and shows a server error', () => {
        const wrapper = mount(CompetitionPicker, {
            props: { modelValue: '', options: undefined, error: 'Pick one.' },
            global,
        });

        expect(wrapper.text()).toContain('This brand has no competitions yet.');
        expect(wrapper.get('.error').text()).toBe('Pick one.');
        // No options means no stored id can be called unknown.
        expect(wrapper.findAll('option')).toHaveLength(1);
    });

    it('emits the picked id', async () => {
        const wrapper = mount(CompetitionPicker, {
            props: { modelValue: '', options },
            global,
        });

        await wrapper.get('select').setValue('c1');

        expect(wrapper.emitted('update:modelValue')).toEqual([['c1']]);
    });
});

describe('EventPicker', () => {
    it('offers the events that have competitions and warns about one that is not listed', async () => {
        const wrapper = mount(EventPicker, {
            props: { modelValue: 'e2', options },
            global,
        });

        expect(
            wrapper.findAll('option').map((option) => option.text()),
        ).toEqual(['Choose an event', 'SXLan 2027', 'Invite Only']);
        expect(wrapper.get('[role="status"]').text()).toContain(
            'not publicly listed',
        );

        await wrapper.setProps({ modelValue: 'e1' });

        expect(wrapper.find('[role="status"]').exists()).toBe(false);
    });

    it('says no event has competitions yet', () => {
        const wrapper = mount(EventPicker, {
            props: {
                modelValue: '',
                options: { events: [], competitions: [] },
            },
            global,
        });

        expect(wrapper.text()).toContain(
            'No event of this brand has competitions yet.',
        );
    });
});

describe('the four editors', () => {
    it("write the picked event and an optional heading into the list block's payload", async () => {
        const wrapper = mount(CompetitionListEditor, {
            props: {
                modelValue: { eventId: '', heading: null },
                errors: {},
                context,
                options,
            },
            global,
        });

        await wrapper.get('select').setValue('e1');
        await wrapper.get('input').setValue('Turniere');

        expect(wrapper.emitted('update:modelValue')).toEqual([
            [{ eventId: 'e1', heading: null }],
            [{ eventId: '', heading: 'Turniere' }],
        ]);
    });

    it('write the picked competition into the widget, countdown and participant payloads', async () => {
        for (const [editor, payload] of [
            [CompetitionWidgetEditor, { competitionId: '', heading: null }],
            [CompetitionCountdownEditor, { competitionId: '', label: null }],
            [
                CompetitionParticipantsEditor,
                { competitionId: '', heading: null, showMembers: true },
            ],
        ] as const) {
            const wrapper = mount(editor, {
                props: {
                    modelValue: payload as never,
                    errors: {},
                    context,
                    options,
                },
                global,
            });

            await wrapper.get('select').setValue('c1');

            expect(wrapper.emitted('update:modelValue')?.[0]).toEqual([
                { ...payload, competitionId: 'c1' },
            ]);
        }
    });

    it('lets the organizer switch the players off, and says they show as usernames only', async () => {
        const wrapper = mount(CompetitionParticipantsEditor, {
            props: {
                modelValue: {
                    competitionId: 'c1',
                    heading: null,
                    showMembers: true,
                },
                errors: {},
                context,
                options,
            },
            global,
        });

        expect(wrapper.text()).toContain('never their real name');

        await wrapper.get('input[type="checkbox"]').setValue(false);

        expect(wrapper.emitted('update:modelValue')?.[0]).toEqual([
            { competitionId: 'c1', heading: null, showMembers: false },
        ]);
    });
});
