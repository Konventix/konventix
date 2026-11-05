// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { reactive } from 'vue';
import StagesPanel from './StagesPanel.vue';

/**
 * #679: the form for another stage starts collapsed, so it is not mistaken
 * for the first stage's settings; the add itself is unchanged.
 */
const state = vi.hoisted(() => ({
    form: null as null | Record<string, any>,
    post: vi.fn(),
}));

vi.mock('@inertiajs/vue3', () => ({
    router: { delete: vi.fn() },
    useForm: (data: Record<string, unknown>) => {
        const initial = JSON.parse(JSON.stringify(data));
        state.form = reactive({
            ...data,
            errors: {},
            processing: false,
            post: state.post,
            reset: vi.fn(() => Object.assign(state.form!, initial)),
            clearErrors: vi.fn(() => {
                state.form!.errors = {};
            }),
        });

        return state.form;
    },
}));
vi.mock('@/routes/admin/competition-stages', () => ({
    destroy: () => ({ url: '/stages/x' }),
}));
vi.mock('@/routes/admin/competitions/stages', () => ({
    store: () => ({ url: '/competitions/c1/stages' }),
}));

function stage(sequence: number, advanceCount: number | null) {
    return {
        id: `s${sequence}`,
        sequence,
        name: sequence === 1 ? 'Event-Rennen' : 'Final',
        format: 'grand_prix',
        advanceCount,
        generated: false,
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
});
