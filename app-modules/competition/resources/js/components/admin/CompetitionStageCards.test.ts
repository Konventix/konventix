// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';
import { reactive } from 'vue';
import CompetitionCreateStageCard from './CompetitionCreateStageCard.vue';
import CompetitionEditStageCard from './CompetitionEditStageCard.vue';

/**
 * #774: the "First stage" card takes best-of, Swiss rounds and group shape
 * like a later stage does; a drawn bracket freezes them.
 */
function form(format: string, settings: Record<string, any> | null = null) {
    return reactive({
        stageName: 'Playoffs',
        stageFormat: format,
        stageSettings: settings,
        maxEntrants: null,
        errors: {} as Record<string, string>,
    });
}

const mountOptions = {
    global: {
        mocks: { $t: (key: string) => key },
    },
};

describe('CompetitionCreateStageCard', () => {
    it('sets best-of for single elimination', async () => {
        const f = form('single_elimination');
        const wrapper = mount(CompetitionCreateStageCard, {
            props: {
                competitionForm: f as never,
                stageFormats: ['single_elimination'],
            },
            ...mountOptions,
        });

        await wrapper.find('#single_elimination-best-of').setValue('3');

        expect(f.stageSettings).toEqual({ best_of: 3 });
    });

    it('shows Swiss rounds for swiss, and the server error under stageSettings', () => {
        const f = form('swiss');
        f.errors['stageSettings.best_of'] = 'Too many';
        const wrapper = mount(CompetitionCreateStageCard, {
            props: { competitionForm: f as never, stageFormats: ['swiss'] },
            ...mountOptions,
        });

        expect(wrapper.find('#swiss-total-rounds').exists()).toBe(true);
        expect(wrapper.text()).toContain('Too many');
    });

    it('keeps the Grand Prix ruleset for grand_prix', () => {
        const wrapper = mount(CompetitionCreateStageCard, {
            props: {
                competitionForm: form('grand_prix') as never,
                stageFormats: ['grand_prix'],
            },
            ...mountOptions,
        });

        expect(
            wrapper.find('[data-testid="grand-prix-settings"]').exists(),
        ).toBe(true);
    });
});

describe('CompetitionEditStageCard', () => {
    it('freezes best-of once the bracket is drawn', () => {
        const wrapper = mount(CompetitionEditStageCard, {
            props: {
                competitionForm: form('single_elimination', {
                    best_of: 3,
                }) as never,
                stageGenerated: true,
                stageFormats: ['single_elimination'],
            },
            ...mountOptions,
        });

        expect(
            wrapper.find('#single_elimination-best-of').attributes('disabled'),
        ).toBeDefined();
    });

    it('lets best-of change before the draw', () => {
        const wrapper = mount(CompetitionEditStageCard, {
            props: {
                competitionForm: form('single_elimination', {
                    best_of: 3,
                }) as never,
                stageGenerated: false,
                stageFormats: ['single_elimination'],
            },
            ...mountOptions,
        });

        expect(
            wrapper.find('#single_elimination-best-of').attributes('disabled'),
        ).toBeUndefined();
    });
});
