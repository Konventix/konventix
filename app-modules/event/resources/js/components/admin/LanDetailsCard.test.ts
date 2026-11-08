// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import { reactive } from 'vue';

/**
 * The event's LAN details card (D-PUB-01, #757): a policy is the sum of the
 * flags ticked, in the LAN Party Publishing Standard's own values, and the
 * save goes to the event's own route.
 */
const put = vi.fn();

vi.mock('@inertiajs/vue3', () => ({
    useForm: (initial: Record<string, unknown>) => {
        const form = reactive({
            ...structuredClone(initial),
            errors: {} as Record<string, string>,
            processing: false,
            isDirty: false,
            put(url: string, options: unknown) {
                put(url, { ...form }, options);
            },
        });

        return form;
    },
}));
vi.mock('@/routes/admin/events/lan-details', () => ({
    update: (event: string) => ({ url: `/admin/events/${event}/lan-details` }),
}));
vi.mock('@/composables/useUnsavedChanges', () => ({
    useUnsavedChanges: vi.fn(),
}));

import LanDetailsCard from './LanDetailsCard.vue';

const card = {
    eventId: 'e1',
    details: {
        notListed: false,
        attendanceMode: 1,
        sleeping: 4,
        hasShowers: false,
        alcoholPolicy: 0,
        smokingPolicy: 0,
        agePolicy: 0,
        foodPolicy: 0,
        networkMbps: null,
        internetMbps: null,
        wifiMbps: null,
    },
    fields: [
        {
            property: 'sleeping',
            label: 'Sleeping',
            options: [
                { value: 1, label: 'Not overnight' },
                { value: 4, label: 'Shared room' },
                { value: 8, label: 'Camping' },
            ],
        },
    ],
} as never;

const mountCard = () =>
    mount(LanDetailsCard, {
        props: { card },
        global: { mocks: { $t: (key: string) => key } },
    });

describe('LanDetailsCard', () => {
    it('ticks the flags the saved sum contains', () => {
        const boxes = mountCard().findAll('fieldset input[type="checkbox"]');

        expect(
            boxes.map((box) => (box.element as HTMLInputElement).checked),
        ).toEqual([false, true, false]);
    });

    it('adds and removes a flag from the sum, leaving the others', async () => {
        const wrapper = mountCard();
        const boxes = wrapper.findAll('fieldset input[type="checkbox"]');

        await boxes[2].setValue(true);
        await wrapper.find('form').trigger('submit');
        expect(put).toHaveBeenLastCalledWith(
            '/admin/events/e1/lan-details',
            expect.objectContaining({ sleeping: 12 }),
            { preserveScroll: true },
        );

        await boxes[1].setValue(false);
        await wrapper.find('form').trigger('submit');
        expect(put).toHaveBeenLastCalledWith(
            '/admin/events/e1/lan-details',
            expect.objectContaining({ sleeping: 8 }),
            { preserveScroll: true },
        );
    });
});
