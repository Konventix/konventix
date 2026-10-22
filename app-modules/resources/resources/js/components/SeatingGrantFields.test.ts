// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';
import { Checkbox } from '@/components/ui/checkbox';
import SeatingGrantFields from './SeatingGrantFields.vue';

/**
 * The "Whole row" switch of the type editor's seating slot (#611, ADR-0090):
 * on, it makes the seating grant a row grant the guards accept — the range
 * starting at the type's admissions, holders picking, one row per grant —
 * and says what the buyer gets; off, it clears the range. The guards'
 * refusals land at the fields they name.
 */
type Grant = Konventix.Registration.Data.GrantData;

const translate = (key: string, replacements: Record<string, string> = {}) =>
    Object.entries(replacements).reduce(
        (text, [name, value]) => text.replaceAll(`:${name}`, value),
        key,
    );

const global = {
    mocks: {
        $t: translate,
        $tChoice: (
            key: string,
            count: number,
            replacements: Record<string, string> = {},
        ) => {
            const [one, many] = key.split('|');
            const form = (count === 1 ? one : many).replace(
                /^\{1\} |^\[0,\*\] /,
                '',
            );

            return translate(form, { count: String(count), ...replacements });
        },
    },
};

function grant(overrides: Partial<Grant> = {}): Grant {
    return {
        kind: 'seating',
        role: 'row',
        quantity: 2,
        resourceTypeId: null,
        resourceTypeIds: ['cat-1'],
        seatingMode: 'assign',
        rowSeatsMin: null,
        rowSeatsMax: null,
        ...overrides,
    } as Grant;
}

function mountFields(
    props: Partial<{
        modelValue: Grant;
        admissions: number;
        errors: Record<string, string>;
    }> = {},
) {
    return mount(SeatingGrantFields, {
        props: {
            modelValue: grant(),
            categories: [],
            admissions: 6,
            fieldPrefix: 'grants.1',
            ...props,
        },
        global,
    });
}

/** The only checkbox while the event has no categories: "Whole row". */
function wholeRowSwitch(wrapper: ReturnType<typeof mountFields>) {
    return wrapper.findComponent(Checkbox);
}

describe('SeatingGrantFields whole row', () => {
    it('turns a seating grant into a row grant the guards accept', async () => {
        const wrapper = mountFields();

        await wholeRowSwitch(wrapper).vm.$emit('update:modelValue', true);

        expect(wrapper.emitted('update:modelValue')?.[0]?.[0]).toMatchObject({
            quantity: 1,
            seatingMode: 'pick',
            rowSeatsMin: 6,
            rowSeatsMax: 6,
        });
    });

    it('starts a row at two seats for a type of one person', async () => {
        const wrapper = mountFields({ admissions: 1 });

        await wholeRowSwitch(wrapper).vm.$emit('update:modelValue', true);

        expect(wrapper.emitted('update:modelValue')?.[0]?.[0]).toMatchObject({
            rowSeatsMin: 2,
            rowSeatsMax: 2,
        });
    });

    it('clears the range when switched off', async () => {
        const wrapper = mountFields({
            modelValue: grant({ rowSeatsMin: 6, rowSeatsMax: 10 }),
        });

        await wholeRowSwitch(wrapper).vm.$emit('update:modelValue', false);

        expect(wrapper.emitted('update:modelValue')?.[0]?.[0]).toMatchObject({
            rowSeatsMin: null,
            rowSeatsMax: null,
        });
    });

    it('says what the buyer gets and edits both bounds', async () => {
        const wrapper = mountFields({
            modelValue: grant({
                seatingMode: 'pick',
                rowSeatsMin: 6,
                rowSeatsMax: 10,
            }),
        });

        expect(wrapper.text()).toContain('6 people, one row of 6 to 10 seats.');

        await wrapper.get('#grants-1-rowSeatsMax').setValue('12');

        expect(wrapper.emitted('update:modelValue')?.at(-1)?.[0]).toMatchObject(
            { rowSeatsMin: 6, rowSeatsMax: 12 },
        );

        await wrapper.get('#grants-1-rowSeatsMin').setValue('');

        expect(wrapper.emitted('update:modelValue')?.at(-1)?.[0]).toMatchObject(
            { rowSeatsMin: null },
        );
    });

    it('locks the mode to pick while the grant books a row', () => {
        const wrapper = mountFields({
            modelValue: grant({
                seatingMode: 'pick',
                rowSeatsMin: 6,
                rowSeatsMax: 10,
            }),
        });

        expect(
            wrapper.get('#grants-1-seatingMode').attributes('disabled'),
        ).toBeDefined();
    });

    it('shows a refusal at the field it names', () => {
        const wrapper = mountFields({
            modelValue: grant({
                seatingMode: 'pick',
                rowSeatsMin: 4,
                rowSeatsMax: 10,
            }),
            errors: {
                rowSeatsMin: '6 people need a row of at least 6 seats.',
            },
        });

        const input = wrapper.get('#grants-1-rowSeatsMin');

        expect(input.attributes('aria-invalid')).toBe('true');
        expect(input.attributes('aria-describedby')).toBe(
            'grants-1-rowSeatsMin-error',
        );
        expect(wrapper.get('#grants-1-rowSeatsMin-error').text()).toBe(
            '6 people need a row of at least 6 seats.',
        );
        expect(
            wrapper.get('#grants-1-rowSeatsMax').attributes('aria-invalid'),
        ).toBeUndefined();
    });

    it('offers no range for an ordinary seating grant', () => {
        const wrapper = mountFields({
            modelValue: grant({ seatingMode: 'pick' }),
        });

        expect(wrapper.find('#grants-1-rowSeatsMin').exists()).toBe(false);
        expect(wrapper.text()).toContain(
            'The quantity in this row is the maximum number of places.',
        );
    });
});
