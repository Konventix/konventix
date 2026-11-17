// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import { defineComponent } from 'vue';
import PendingRowTicketsPanel from './PendingRowTicketsPanel.vue';

/**
 * The organiser's list of open row tickets (#614, D-RES-10, R8): the reason
 * each row is held, a transfer's due day marked overdue once it has passed, and
 * the link to the hand-cancellation list of that reason — only where the server
 * offered one. Nothing on the page cancels anything.
 */
vi.mock('laravel-vue-i18n', () => ({
    trans: (key: string) => key,
    getActiveLanguage: () => 'en',
}));
vi.mock('@inertiajs/vue3', () => ({
    Link: defineComponent({
        props: ['href'],
        template: '<a :href="href"><slot /></a>',
    }),
}));

type Pending = Konventix.Resources.Data.PendingRowTicketData;

const transfer: Pending = {
    claimId: 'c1',
    rowLabel: 'Reihe 2',
    seats: 8,
    groupName: 'Die Kellerkinder',
    buyerName: 'Käthe Käuferin',
    buyerUsername: null,
    awaiting: 'bank_transfer',
    dueOn: '2027-05-09',
    overdue: true,
    since: '2027-05-05T08:00:00+00:00',
    registrationUrl: '/admin/registrations/reg1',
    listUrl: '/admin/orders?view=awaiting-settlement',
};
const application: Pending = {
    ...transfer,
    claimId: 'c2',
    rowLabel: 'Reihe 1',
    awaiting: 'approval',
    dueOn: null,
    overdue: false,
    registrationUrl: null,
    listUrl: null,
};
const door: Pending = {
    ...application,
    claimId: 'c3',
    rowLabel: null,
    awaiting: 'on_site',
    listUrl: '/admin/events/ev1/pos',
};

function mountPanel(tickets: Pending[]) {
    return mount(PendingRowTicketsPanel, {
        props: { tickets },
        global: { mocks: { $t: (key: string) => key } },
    });
}

describe('PendingRowTicketsPanel', () => {
    it('names the reason, the seats and the buyer of each open row ticket', () => {
        const rows = mountPanel([transfer, application, door]).findAll(
            'tbody tr',
        );

        expect(rows).toHaveLength(3);
        expect(rows[0].text()).toContain('Reihe 2');
        expect(rows[0].text()).toContain('Bank transfer');
        expect(rows[0].text()).toContain('Käthe Käuferin');
        expect(rows[0].text()).toContain('Die Kellerkinder');
        expect(rows[1].text()).toContain('Approval');
        expect(rows[2].text()).toContain('Payment at the entrance');
        // A claim that holds no row right now has no label to show.
        expect(rows[2].text()).toContain('—');
    });

    it('marks a transfer past its due day, and an application has no day', () => {
        const rows = mountPanel([transfer, application]).findAll('tbody tr');

        expect(rows[0].text()).toContain('Overdue');
        expect(rows[1].text()).not.toContain('Overdue');
    });

    it('links the registration and the cancellation list only where the server offered them', () => {
        const rows = mountPanel([transfer, application, door]).findAll(
            'tbody tr',
        );
        const hrefs = (index: number): string[] =>
            rows[index].findAll('a').map((a) => a.attributes('href') ?? '');

        expect(hrefs(0)).toEqual([
            '/admin/registrations/reg1',
            '/admin/orders?view=awaiting-settlement',
        ]);
        expect(rows[0].text()).toContain('Open unpaid bank transfers');
        expect(hrefs(1)).toEqual([]);
        expect(hrefs(2)).toEqual(['/admin/events/ev1/pos']);
        expect(rows[2].text()).toContain('Open the door desk');
    });

    it('says so when nothing is waiting', () => {
        expect(mountPanel([]).text()).toContain(
            'No row ticket is waiting for an approval or a payment.',
        );
    });
});
