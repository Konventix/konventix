// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';
import TicketStatsEditor from './TicketStatsEditor.vue';

/**
 * The `ticket-stats` editor: the event from the composer's shared context,
 * its registration types from this block's own options, and a placeholder
 * sentence in place of a live preview.
 */
type Data = Konventix.Registration.Data.TicketStatsBlockData;

const options: Konventix.Registration.Data.TicketStatsEditorOptionsData = {
    types: [
        { id: 'a', eventId: 'e1', name: 'Early Bird', visibility: 'public' },
        { id: 'b', eventId: 'e1', name: 'Crew', visibility: 'invite_only' },
        { id: 'c', eventId: 'e2', name: 'Other', visibility: 'public' },
    ],
};

const value = (overrides: Partial<Data> = {}): Data => ({
    eventId: 'e1',
    mode: 'event',
    registrationTypeIds: [],
    display: 'numbers',
    fewLeftThreshold: 10,
    label: null,
    ...overrides,
});

function mountEditor(
    modelValue: Data,
    withOptions: typeof options | null = options,
) {
    return mount(TicketStatsEditor, {
        props: {
            modelValue,
            errors: {},
            context: {
                brandId: 'brand',
                media: [],
                events: [
                    { id: 'e1', name: 'Wintercon', brandId: 'brand' },
                    { id: 'e2', name: 'Summercon', brandId: 'brand' },
                ],
                options: {},
            },
            options: withOptions ?? undefined,
        },
        global: {
            mocks: {
                $t: (key: string, values: Record<string, string> = {}) =>
                    Object.entries(values).reduce(
                        (text, [name, replacement]) =>
                            text.replace(`:${name}`, replacement),
                        key,
                    ),
            },
        },
    });
}

describe('TicketStatsEditor', () => {
    it("lists only the picked event's registration types, and flags a type that is not public", () => {
        const wrapper = mountEditor(value());
        const labels = wrapper
            .findAll('input[type="checkbox"]')
            .map((box) => box.element.closest('label')?.textContent ?? '');

        expect(labels).toHaveLength(2);
        expect(labels[0]).toContain('Early Bird');
        expect(labels[0]).not.toContain('Invitation only');
        expect(labels[1]).toContain('Crew');
        expect(labels[1]).toContain('Invitation only');
    });

    it('describes what the block will show instead of previewing it', () => {
        const wrapper = mountEditor(value({ registrationTypeIds: ['a'] }));

        expect(
            wrapper.get('[data-test="ticket-stats-placeholder"]').text(),
        ).toContain(
            'Tickets sold for Wintercon, as one sum over Early Bird. Exact numbers with a bar.',
        );
    });

    it('ticks a type into the selection', async () => {
        const wrapper = mountEditor(value());

        await wrapper.findAll('input[type="checkbox"]')[1].setValue(true);

        expect(wrapper.emitted('update:modelValue')?.[0][0]).toMatchObject({
            registrationTypeIds: ['b'],
        });
    });

    it('starts over with no types when another event is picked', async () => {
        const wrapper = mountEditor(value({ registrationTypeIds: ['a'] }));

        await wrapper.get('select').setValue('e2');

        expect(wrapper.emitted('update:modelValue')?.[0][0]).toMatchObject({
            eventId: 'e2',
            registrationTypeIds: [],
        });
    });

    it('switches to a per-type listing and to the status alone', async () => {
        const wrapper = mountEditor(value());
        const radios = wrapper.findAll('input[type="radio"]');

        await radios[1].setValue(true);
        await radios[3].setValue(true);

        expect(wrapper.emitted('update:modelValue')?.[0][0]).toMatchObject({
            mode: 'types',
        });
        expect(wrapper.emitted('update:modelValue')?.[1][0]).toMatchObject({
            display: 'status',
        });
    });

    it('warns that a type reachable by link or invitation only is named in a per-type listing', () => {
        const named = mountEditor(
            value({ mode: 'types', registrationTypeIds: ['b'] }),
        );
        const counted = mountEditor(
            value({ mode: 'event', registrationTypeIds: ['b'] }),
        );

        expect(named.text()).toContain('is named on the public page');
        expect(counted.text()).not.toContain('is named on the public page');
    });

    it('says so when the event has no registration types that grant an admission or a seat, or the brand offered no options', () => {
        expect(mountEditor(value({ eventId: 'e3' })).text()).toContain(
            'This event has no registration types that grant an admission or a seat yet.',
        );
        expect(mountEditor(value(), null).text()).toContain(
            'This event has no registration types that grant an admission or a seat yet.',
        );
    });

    describe('a stored selection of a type the picker no longer offers (D-REG-34)', () => {
        it('ticks nothing for it, says the block shows nothing, and drops it with the next tick', async () => {
            const wrapper = mountEditor(
                value({ registrationTypeIds: ['grantless'] }),
            );
            const boxes = wrapper.findAll('input[type="checkbox"]');

            expect(boxes).toHaveLength(2);
            expect(
                boxes.every(
                    (box) => !(box.element as HTMLInputElement).checked,
                ),
            ).toBe(true);
            expect(
                wrapper.get('[data-test="ticket-stats-placeholder"]').text(),
            ).toContain(
                'The selected registration types are no longer offered, so this block shows nothing.',
            );

            await boxes[0].setValue(true);

            expect(wrapper.emitted('update:modelValue')?.[0][0]).toMatchObject({
                registrationTypeIds: ['a'],
            });
        });

        it('can still be cleared when the event offers no type at all', async () => {
            const wrapper = mountEditor(
                value({ eventId: 'e3', registrationTypeIds: ['grantless'] }),
            );
            const buttons = wrapper.findAll('button');

            expect(buttons.map((button) => button.text())).toEqual(['Clear']);

            await buttons[0].trigger('click');

            expect(wrapper.emitted('update:modelValue')?.[0][0]).toMatchObject({
                registrationTypeIds: [],
            });
        });

        it('offers no buttons for an event with no types and no stored selection', () => {
            expect(
                mountEditor(value({ eventId: 'e3' })).findAll('button'),
            ).toHaveLength(0);
        });
    });

    it('asks for an event first', () => {
        const wrapper = mountEditor(value({ eventId: '' }));

        expect(
            wrapper.get('[data-test="ticket-stats-placeholder"]').text(),
        ).toContain('Choose an event to see what this block will show.');
        expect(wrapper.findAll('input[type="checkbox"]')).toHaveLength(0);
    });
});
