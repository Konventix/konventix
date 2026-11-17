// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';
import { reactive } from 'vue';
import DisciplineDefaultsCard from './DisciplineDefaultsCard.vue';

/**
 * D-GOP-31 (#780): the engine owns "needs Steam". A signup rule weaker than
 * the account the selected mode places players by is warned about, never
 * refused.
 */
function render(rule: string | null, engineAccount: string | null) {
    const form = reactive({
        teamSize: 5,
        avgMatchMinutes: 30,
        allowDraws: false,
        requiresLinkedProvider: rule,
        errors: {},
    });

    return mount(DisciplineDefaultsCard, {
        props: {
            disciplineForm: form as never,
            frozen: false,
            linkedProviders: [{ value: 'steam', label: 'Steam' }],
            engineAccount,
        },
        global: { mocks: { $t: (key: string) => key } },
    });
}

describe('DisciplineDefaultsCard', () => {
    it('warns when the rule is weaker than the mode needs', () => {
        expect(
            render(null, 'steam')
                .find('[data-test="linked-provider-weaker"]')
                .exists(),
        ).toBe(true);
    });

    it('stays quiet when the rule matches, or the mode needs no account', () => {
        expect(
            render('steam', 'steam')
                .find('[data-test="linked-provider-weaker"]')
                .exists(),
        ).toBe(false);
        expect(
            render(null, null)
                .find('[data-test="linked-provider-weaker"]')
                .exists(),
        ).toBe(false);
    });
});
