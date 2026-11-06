// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { reactive } from 'vue';
import StagesPanel from './StagesPanel.vue';

/**
 * #679: the form for another stage starts collapsed, so it is not mistaken
 * for the first stage's settings; the add itself is unchanged.
 * #681: a later stage that has not started can be edited in its own row.
 * `useForm` is called twice, add first, edit second.
 */
const state = vi.hoisted(() => ({
    form: null as null | Record<string, any>,
    editForm: null as null | Record<string, any>,
    post: vi.fn(),
    put: vi.fn(),
    calls: 0,
}));

vi.mock('@inertiajs/vue3', () => ({
    router: { delete: vi.fn() },
    useForm: (data: Record<string, unknown>) => {
        const initial = JSON.parse(JSON.stringify(data));
        const isEdit = state.calls++ % 2 === 1;
        const made: Record<string, any> = reactive({
            ...data,
            errors: {},
            processing: false,
            post: state.post,
            put: state.put,
            reset: vi.fn(() => Object.assign(made, initial)),
            clearErrors: vi.fn(() => {
                made.errors = {};
            }),
        });

        if (isEdit) {
            state.editForm = made;
        } else {
            state.form = made;
        }

        return made;
    },
}));
vi.mock('@/routes/admin/competition-stages', () => ({
    destroy: () => ({ url: '/stages/x' }),
    update: (id: string) => ({ url: `/stages/${id}` }),
}));
vi.mock('@/routes/admin/competitions/stages', () => ({
    store: () => ({ url: '/competitions/c1/stages' }),
}));

function stage(
    sequence: number,
    advanceCount: number | null,
    extra: Record<string, unknown> = {},
) {
    return {
        id: `s${sequence}`,
        sequence,
        name: sequence === 1 ? 'Event-Rennen' : 'Final',
        format: 'grand_prix',
        entrySource: sequence === 1 ? 'signup' : 'previous_stage',
        advanceCount,
        generated: false,
        started: false,
        settings: null,
        ...extra,
    };
}

function render(canManage = true, stages = [stage(1, 4), stage(2, null)]) {
    return mount(StagesPanel, {
        props: {
            competitionId: 'c1',
            stages: stages as never,
            formats: ['single_elimination', 'grand_prix'],
            canManage,
        },
        global: {
            mocks: {
                $t: (key: string, params: Record<string, string> = {}) =>
                    key.replace(/:(\w+)/g, (_, name) => params[name] ?? name),
            },
            stubs: { StageSettingsFields: true },
        },
    });
}

const openButton = (w: ReturnType<typeof render>) =>
    w.findAll('button').find((b) => b.text() === 'Add another stage')!;

describe('StagesPanel', () => {
    beforeEach(() => {
        state.post.mockReset();
        state.put.mockReset();
        state.calls = 0;
    });

    it('starts collapsed with no input in the DOM', () => {
        const wrapper = render();

        expect(wrapper.find('input').exists()).toBe(false);
        expect(wrapper.find('select').exists()).toBe(false);
        expect(wrapper.find('form').exists()).toBe(false);
        expect(openButton(wrapper).exists()).toBe(true);
    });

    it('opens with its own heading and the sentence on what it does', async () => {
        const wrapper = render();

        await openButton(wrapper).trigger('click');

        expect(wrapper.find('form h3').text()).toBe('Add another stage');
        expect(wrapper.find('form').text()).toContain(
            'Adds a stage after the last one. The stages above stay as they are.',
        );
        expect(wrapper.find('#new-stage-name').exists()).toBe(true);
    });

    it('posts the same payload as before and collapses on success', async () => {
        let sent: unknown = null;
        state.post.mockImplementation((_url: string, options: any) => {
            const { name, format, entrySource, advanceCount, settings } =
                state.form!;
            sent = { name, format, entrySource, advanceCount, settings };
            options.onSuccess();
        });
        const wrapper = render();

        await openButton(wrapper).trigger('click');
        await wrapper.find('#new-stage-name').setValue('Playoffs');
        await wrapper.find('form').trigger('submit');

        expect(state.post).toHaveBeenCalledWith(
            '/competitions/c1/stages',
            expect.objectContaining({ preserveScroll: true }),
        );
        expect(sent).toMatchObject({
            name: 'Playoffs',
            format: 'single_elimination',
            entrySource: 'previous_stage',
            advanceCount: 4,
            settings: null,
        });
        expect(wrapper.find('form').exists()).toBe(false);
        expect(openButton(wrapper).exists()).toBe(true);
    });

    it('stays open with the errors when the add fails', async () => {
        state.post.mockImplementation(() => {
            state.form!.errors = { name: 'The name is required.' };
        });
        const wrapper = render();

        await openButton(wrapper).trigger('click');
        await wrapper.find('form').trigger('submit');

        expect(wrapper.find('form').exists()).toBe(true);
        expect(wrapper.text()).toContain('The name is required.');
    });

    it('shows no button and no form to a viewer', () => {
        const wrapper = render(false);

        expect(wrapper.find('form').exists()).toBe(false);
        expect(wrapper.find('input').exists()).toBe(false);
        expect(wrapper.text()).not.toContain('Add another stage');
        expect(wrapper.text()).toContain('Event-Rennen');
    });

    it('points the first stage to its settings above and only that one', () => {
        const wrapper = render();
        const items = wrapper.findAll('li');

        expect(items[0].text()).toContain('Its settings are above, under');
        expect(items[0].find('a').attributes('href')).toBe('#first-stage');
        expect(items[0].find('a').text()).toBe('First stage');
        expect(items[1].text()).not.toContain('Its settings are above');
    });

    it('shows how many advance on a stage that has one behind it, not on the last', () => {
        const two = render();

        expect(two.findAll('li')[0].text()).toContain('4 advance');
        expect(two.findAll('li')[1].text()).not.toContain('advance');

        const single = render(true, [stage(1, 4)]);

        expect(single.findAll('li')[0].text()).not.toContain('advance');
    });

    describe('editing a later stage (#681)', () => {
        const editButtons = (w: ReturnType<typeof render>) =>
            w.findAll('[data-action="edit-stage"]');

        // Three stages: the first is "First stage"'s, the second is eligible,
        // the third has started.
        const three = () => [
            stage(1, 4),
            stage(2, 6, {
                name: 'Playoffs',
                format: 'double_elimination',
                settings: { best_of: 3 },
            }),
            stage(3, null, { started: true, generated: true }),
        ];

        it('offers the control only on a later stage that has not started', () => {
            const wrapper = render(true, three());
            const items = wrapper.findAll('li');

            expect(editButtons(wrapper)).toHaveLength(1);
            expect(items[0].find('[data-action="edit-stage"]').exists()).toBe(
                false,
            );
            expect(items[1].find('[data-action="edit-stage"]').exists()).toBe(
                true,
            );
            expect(items[2].find('[data-action="edit-stage"]').exists()).toBe(
                false,
            );
            // The first stage keeps its hint.
            expect(items[0].text()).toContain('Its settings are above, under');
        });

        it('offers nothing to a viewer', () => {
            const wrapper = render(false, three());

            expect(editButtons(wrapper)).toHaveLength(0);
            expect(wrapper.find('form').exists()).toBe(false);
        });

        it("opens inside the stage row, prefilled with the stage's real values", async () => {
            const wrapper = render(true, three());

            await editButtons(wrapper)[0].trigger('click');

            const row = wrapper.findAll('li')[1];
            const form = row.find('form[data-form="edit-stage"]');

            expect(form.exists()).toBe(true);
            expect(wrapper.findAll('li')[0].find('form').exists()).toBe(false);
            expect(form.find('h3').text()).toBe('Edit stage 2');
            expect(form.text()).toContain(
                'How many advance is kept on stage 1.',
            );
            expect(state.editForm).toMatchObject({
                name: 'Playoffs',
                format: 'double_elimination',
                entrySource: 'previous_stage',
                // Stored on the stage before: the number on the row above.
                advanceCount: 4,
                settings: { best_of: 3 },
            });
            expect(
                (form.find('#edit-stage-s2-name').element as HTMLInputElement)
                    .value,
            ).toBe('Playoffs');
            expect(
                (
                    form.find('#edit-stage-s2-advance')
                        .element as HTMLInputElement
                ).value,
            ).toBe('4');
        });

        it('saves the right payload to the stage and closes', async () => {
            let sent: unknown = null;
            state.put.mockImplementation((url: string, options: any) => {
                const { name, format, entrySource, advanceCount, settings } =
                    state.editForm!;
                sent = {
                    url,
                    name,
                    format,
                    entrySource,
                    advanceCount,
                    settings,
                };
                options.onSuccess();
            });
            const wrapper = render(true, three());

            await editButtons(wrapper)[0].trigger('click');
            await wrapper.find('#edit-stage-s2-name').setValue('Grand Final');
            await wrapper.find('#edit-stage-s2-advance').setValue('6');
            await wrapper
                .find('form[data-form="edit-stage"]')
                .trigger('submit');

            expect(sent).toEqual({
                url: '/stages/s2',
                name: 'Grand Final',
                format: 'double_elimination',
                entrySource: 'previous_stage',
                advanceCount: 6,
                settings: { best_of: 3 },
            });
            expect(state.put).toHaveBeenCalledWith(
                '/stages/s2',
                expect.objectContaining({ preserveScroll: true }),
            );
            expect(wrapper.find('form').exists()).toBe(false);
            expect(editButtons(wrapper)).toHaveLength(1);
        });

        it('stays open with the errors when the save fails', async () => {
            state.put.mockImplementation(() => {
                state.editForm!.errors = {
                    advanceCount: 'Too many advance.',
                    desk: 'That stage has started.',
                };
            });
            const wrapper = render(true, three());

            await editButtons(wrapper)[0].trigger('click');
            await wrapper
                .find('form[data-form="edit-stage"]')
                .trigger('submit');

            expect(wrapper.find('form[data-form="edit-stage"]').exists()).toBe(
                true,
            );
            expect(wrapper.text()).toContain('Too many advance.');
            expect(wrapper.text()).toContain('That stage has started.');
        });

        it('discards what was typed on cancel, and reopens with the real values', async () => {
            const wrapper = render(true, three());

            await editButtons(wrapper)[0].trigger('click');
            await wrapper.find('#edit-stage-s2-name').setValue('Typed over');
            const cancel = wrapper
                .find('form[data-form="edit-stage"]')
                .findAll('button')
                .find((b) => b.text() === 'Cancel')!;
            await cancel.trigger('click');

            expect(wrapper.find('form').exists()).toBe(false);
            expect(state.put).not.toHaveBeenCalled();

            await editButtons(wrapper)[0].trigger('click');

            expect(
                (
                    wrapper.find('#edit-stage-s2-name')
                        .element as HTMLInputElement
                ).value,
            ).toBe('Playoffs');
        });

        it('edits one stage at a time', async () => {
            const stages = [
                stage(1, 4),
                stage(2, 6, { name: 'Two' }),
                stage(3, null, { name: 'Three' }),
            ];
            const wrapper = render(true, stages);

            await editButtons(wrapper)[0].trigger('click');
            await editButtons(wrapper)[0].trigger('click');

            expect(
                wrapper.findAll('form[data-form="edit-stage"]'),
            ).toHaveLength(1);
            expect(
                wrapper
                    .findAll('li')[2]
                    .find('form[data-form="edit-stage"]')
                    .exists(),
            ).toBe(true);
            expect(state.editForm!.name).toBe('Three');
            // Three has the number of stage two on the row above: stage two's own.
            expect(state.editForm!.advanceCount).toBe(6);
        });

        it('keeps add independent: opening, typing in and cancelling one leaves the other alone', async () => {
            const wrapper = render(true, three());

            await openButton(wrapper).trigger('click');
            await wrapper.find('#new-stage-name').setValue('Typed in add');
            await editButtons(wrapper)[0].trigger('click');

            expect(wrapper.find('#new-stage-name').exists()).toBe(true);
            expect(state.form!.name).toBe('Typed in add');
            expect(state.editForm!.name).toBe('Playoffs');

            const editCancel = wrapper
                .find('form[data-form="edit-stage"]')
                .findAll('button')
                .find((b) => b.text() === 'Cancel')!;
            await editCancel.trigger('click');

            expect(state.form!.name).toBe('Typed in add');
            expect(wrapper.find('#new-stage-name').exists()).toBe(true);
            expect(state.post).not.toHaveBeenCalled();
            expect(state.put).not.toHaveBeenCalled();
        });
    });
});
