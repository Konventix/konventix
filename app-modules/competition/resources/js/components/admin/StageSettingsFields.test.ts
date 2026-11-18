// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import StageSettingsFields from './StageSettingsFields.vue';

/**
 * #793: a Swiss stage's late-entry rules and draws. They are saved under the
 * keys the server validates (`late_entry_until_round`, `missed_round_points`,
 * `allow_draws`) and leave the stage's other settings alone.
 */
function swiss(modelValue: Record<string, unknown> | null = null) {
    return mount(StageSettingsFields, {
        props: { format: 'swiss', modelValue },
        global: {
            mocks: { $t: (key: string) => key },
            stubs: { InputError: true },
        },
    });
}

describe('StageSettingsFields for a Swiss stage', () => {
    it('offers late entry, the points for a missed round and draws', () => {
        const wrapper = swiss();

        expect(wrapper.find('#swiss-late-entry').exists()).toBe(true);
        expect(wrapper.find('#swiss-missed-points').exists()).toBe(true);
        expect(wrapper.find('#swiss-allow-draws').exists()).toBe(true);
    });

    it('saves the limit as a number and drops it when emptied', async () => {
        const wrapper = swiss({ best_of: 1 });

        await wrapper.find('#swiss-late-entry').setValue('3');
        expect(wrapper.emitted('update:modelValue')?.at(-1)).toEqual([
            { best_of: 1, late_entry_until_round: 3 },
        ]);

        const set = swiss({ late_entry_until_round: 3 });
        await set.find('#swiss-late-entry').setValue('');
        expect(set.emitted('update:modelValue')?.at(-1)).toEqual([null]);
    });

    it('saves a missed round as half a point or none', async () => {
        const wrapper = swiss();

        await wrapper.find('#swiss-missed-points').setValue('0.5');
        expect(wrapper.emitted('update:modelValue')?.at(-1)).toEqual([
            { missed_round_points: 0.5 },
        ]);
    });

    it('saves draws as true and leaves the key out when unticked', async () => {
        const wrapper = swiss();

        await wrapper.find('#swiss-allow-draws').setValue(true);
        expect(wrapper.emitted('update:modelValue')?.at(-1)).toEqual([
            { allow_draws: true },
        ]);

        const ticked = swiss({ allow_draws: true });
        await ticked.find('#swiss-allow-draws').setValue(false);
        expect(ticked.emitted('update:modelValue')?.at(-1)).toEqual([null]);
    });

    it('offers none of it on another format', () => {
        const wrapper = mount(StageSettingsFields, {
            props: { format: 'single_elimination', modelValue: null },
            global: { mocks: { $t: (key: string) => key } },
        });

        expect(wrapper.find('#single_elimination-late-entry').exists()).toBe(
            false,
        );
    });
});

/** The hints word their numbers through `trans`, which needs the catalogue; a stub fills the placeholders. */
vi.mock('laravel-vue-i18n', () => ({
    trans: (key: string, replace: Record<string, string> = {}) =>
        Object.entries(replace).reduce(
            (text, [name, value]) => text.replaceAll(`:${name}`, value),
            key,
        ),
}));

describe('StageSettingsFields hints for a Swiss stage (#797)', () => {
    function sized(
        modelValue: Record<string, unknown> | null,
        fieldSize: number | null,
    ) {
        return mount(StageSettingsFields, {
            props: { format: 'swiss', modelValue, fieldSize },
            global: {
                mocks: { $t: (key: string) => key },
                stubs: { InputError: true },
            },
        });
    }

    it('says how many rounds an automatic count gives', () => {
        expect(sized(null, 4).text()).toContain(
            '4 players: 2 rounds. Set the number of rounds for more.',
        );
    });

    it('says nothing about rounds where the field size is unknown or the count is typed', () => {
        expect(sized(null, null).text()).not.toContain('players:');
        expect(sized({ total_rounds: 3 }, 4).text()).not.toContain('players:');
    });

    it('hints, without an error, when late entry reaches past the last round', () => {
        const wrapper = sized({ late_entry_until_round: 4 }, 4);

        expect(wrapper.text()).toContain(
            'The stage has only 2 rounds, so late entry ends with round 2, not round 4.',
        );
        expect(sized({ late_entry_until_round: 2 }, 4).text()).not.toContain(
            'The stage has only',
        );
        expect(
            sized({ late_entry_until_round: 4, total_rounds: 5 }, 4).text(),
        ).not.toContain('The stage has only');
    });
});
