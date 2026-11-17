// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';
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
