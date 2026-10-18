// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';
import PeriodPicker from './PeriodPicker.vue';

/**
 * The dashboard's period picker (#503): a preset applies at once, a
 * custom range on "Show period", and the zone the days are cut in is said.
 */
const DateFieldStub = {
    name: 'DateField',
    props: ['modelValue', 'id', 'label', 'min', 'max'],
    emits: ['update:modelValue'],
    template:
        '<input :id="id" :value="modelValue" @input="$emit(\'update:modelValue\', $event.target.value)" />',
};

function mountPicker(preset = '30d') {
    return mount(PeriodPicker, {
        props: {
            period: {
                key:
                    preset === 'custom'
                        ? 'custom:2026-08-01:2026-10-17'
                        : preset,
                preset,
                from: '2026-09-18',
                to: '2026-10-17',
                bucket: 'day',
                timezone: 'Europe/Berlin',
            },
        },
        global: {
            mocks: {
                $t: (key: string, replace?: Record<string, string>) =>
                    Object.entries(replace ?? {}).reduce(
                        (text, [name, value]) =>
                            text.replace(`:${name}`, value),
                        key,
                    ),
            },
            stubs: { DateField: DateFieldStub },
        },
    });
}

describe('PeriodPicker', () => {
    it('starts on the current preset, says the zone and emits a new preset at once', async () => {
        const wrapper = mountPicker();

        expect(
            (wrapper.find('select').element as HTMLSelectElement).value,
        ).toBe('30d');
        expect(wrapper.text()).toContain('Times in Europe/Berlin');

        await wrapper.find('select').setValue('90d');

        expect(wrapper.emitted('change')).toEqual([[{ period: '90d' }]]);
        expect(wrapper.find('#dashboard-period-from').exists()).toBe(false);
    });

    it('asks for two days on a custom range and emits them on "Show period"', async () => {
        const wrapper = mountPicker();

        await wrapper.find('select').setValue('custom');
        expect(wrapper.emitted('change')).toBeUndefined();

        await wrapper.find('#dashboard-period-from').setValue('2026-08-01');
        await wrapper.find('#dashboard-period-to').setValue('2026-09-30');
        await wrapper.find('[data-test="period-apply"]').trigger('click');

        expect(wrapper.emitted('change')).toEqual([
            [{ period: 'custom', from: '2026-08-01', to: '2026-09-30' }],
        ]);
    });

    it('opens on a custom period with its days filled in', () => {
        const wrapper = mountPicker('custom');

        expect(
            (wrapper.find('#dashboard-period-from').element as HTMLInputElement)
                .value,
        ).toBe('2026-09-18');
    });
});
