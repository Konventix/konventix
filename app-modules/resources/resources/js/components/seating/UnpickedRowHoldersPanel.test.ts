// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import { defineComponent } from 'vue';
import UnpickedRowHoldersPanel from './UnpickedRowHoldersPanel.vue';

/**
 * The organiser's list of row tickets without a seat (#614, D-RES-13): one
 * line per ticket with its row, group, holder or "Not handed out", buyer and
 * the last reminder, filterable by row. The real table renders it.
 */
vi.mock('laravel-vue-i18n', () => ({ trans: (key: string) => key }));
vi.mock('@inertiajs/vue3', () => ({
    Link: defineComponent({
        props: ['href'],
        template: '<a :href="href"><slot /></a>',
    }),
}));

type Holder = Konventix.Resources.Data.UnpickedRowHolderData;

const anna: Holder = {
    admissionId: 't1',
    claimId: 'c1',
    rowId: 'r3',
    rowLabel: 'Reihe 3',
    groupName: 'Die Kellerkinder',
    holderName: 'Anna Beispiel',
    holderUsername: null,
    buyerName: 'Käthe Käuferin',
    buyerUsername: null,
    registrationUrl: '/admin/registrations/reg1',
    lastReminderAt: '2027-06-08T07:00:00+00:00',
};
const unhanded: Holder = {
    ...anna,
    admissionId: 't2',
    holderName: null,
    holderUsername: null,
    lastReminderAt: null,
};
const otherRow: Holder = {
    ...anna,
    admissionId: 't3',
    claimId: 'c2',
    rowId: 'r10',
    rowLabel: 'Reihe 10',
    groupName: null,
    registrationUrl: null,
};

function mountPanel(holders: Holder[]) {
    return mount(UnpickedRowHoldersPanel, {
        props: { holders },
        global: { mocks: { $t: (key: string) => key } },
    });
}

describe('UnpickedRowHoldersPanel', () => {
    it('lists each ticket with who holds it, or "Not handed out" where nobody does', () => {
        const wrapper = mountPanel([anna, unhanded]);
        const rows = wrapper.findAll('tbody tr');

        expect(rows).toHaveLength(2);
        expect(rows[0].text()).toContain('Reihe 3');
        expect(rows[0].text()).toContain('Die Kellerkinder');
        expect(rows[0].text()).toContain('Anna Beispiel');
        expect(rows[0].text()).toContain('Käthe Käuferin');
        expect(rows[1].text()).toContain('Not handed out');
        // The row links the buyer's registration where the viewer may open it.
        expect(rows[0].find('a').attributes('href')).toBe(
            '/admin/registrations/reg1',
        );
    });

    it('says so when every ticket has a seat', () => {
        const wrapper = mountPanel([]);

        expect(wrapper.text()).toContain(
            'Every ticket of a row ticket has a seat.',
        );
    });

    it('offers a filter by row only when there is more than one row, and narrows the list', async () => {
        const single = mountPanel([anna, unhanded]);

        expect(single.find('[data-test="unpicked-row-filter"]').exists()).toBe(
            false,
        );

        const wrapper = mountPanel([anna, unhanded, otherRow]);
        const filter = wrapper.get('[data-test="unpicked-row-filter"]');

        // Natural order: "Reihe 3" before "Reihe 10".
        expect(filter.findAll('option').map((o) => o.text())).toEqual([
            'All rows',
            'Reihe 3',
            'Reihe 10',
        ]);

        await filter.setValue('r10');

        const rows = wrapper.findAll('tbody tr');

        expect(rows).toHaveLength(1);
        expect(rows[0].text()).toContain('Reihe 10');

        await filter.setValue('');

        expect(wrapper.findAll('tbody tr')).toHaveLength(3);
    });
});
