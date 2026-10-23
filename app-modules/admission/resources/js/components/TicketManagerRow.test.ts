// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import { defineComponent, h } from 'vue';
import TicketManagerRow from './TicketManagerRow.vue';

/**
 * D-ADM-10 (ADR-0092, #621): once the event is over (concluded, archived or
 * cancelled) the buyer's row offers no holder change — no "This one is mine",
 * no "Invite", no "Take back", no invite link to copy — and says the event is
 * over. Withdrawing a standing invitation stays, and the ticket stays
 * reachable. An open event keeps every action it had.
 */
vi.mock('@inertiajs/vue3', () => ({
    Link: defineComponent({
        props: { href: { type: String, default: '' } },
        setup:
            (props, { slots }) =>
            () =>
                h('a', { href: props.href }, slots.default?.()),
    }),
    router: { post: vi.fn(), delete: vi.fn() },
}));
vi.mock('laravel-vue-i18n', () => ({
    trans: (key: string, replacements: Record<string, string> = {}) =>
        Object.entries(replacements).reduce(
            (text, [name, value]) => text.replace(`:${name}`, value),
            key,
        ),
}));
vi.mock('@/lib/datetime', () => ({
    formatDateTime: (value: string) => value,
}));

const closedSentence =
    'This event is over, so its tickets can no longer change hands.';

type Row = Konventix.Admission.Data.ManagedAdmissionData;

function admission(overrides: Partial<Row> = {}): Row {
    return {
        id: '01HADMISSION',
        role: 'visitor',
        state: 'issued',
        holderUserId: null,
        holderUsername: null,
        isSelf: false,
        checkedIn: false,
        invite: null,
        seat: null,
        locks: [],
        ...overrides,
    };
}

function mountRow(row: Row, eventClosed: boolean) {
    return mount(TicketManagerRow, {
        props: { admission: row, managerHoldsOne: false, eventClosed },
        global: {
            mocks: {
                $t: (key: string, replacements: Record<string, string> = {}) =>
                    Object.entries(replacements).reduce(
                        (text, [name, value]) =>
                            text.replace(`:${name}`, value),
                        key,
                    ),
            },
        },
    });
}

function buttonTexts(wrapper: ReturnType<typeof mountRow>): string[] {
    return wrapper.findAll('button').map((button) => button.text());
}

describe('TicketManagerRow, event is over', () => {
    it('offers claim and invite on an open event, and no closing note', () => {
        const wrapper = mountRow(admission(), false);

        expect(buttonTexts(wrapper)).toEqual(['This one is mine', 'Invite']);
        expect(wrapper.text()).not.toContain('Event is over');
        expect(wrapper.text()).not.toContain(closedSentence);
    });

    it('offers take back on an open event for a held ticket', () => {
        const wrapper = mountRow(
            admission({
                holderUserId: '01HHOLDER',
                holderUsername: 'grace',
                state: 'assigned',
            }),
            false,
        );

        expect(buttonTexts(wrapper)).toEqual(['Take back']);
    });

    it('hides claim and invite on a closed event and says it is over', () => {
        const wrapper = mountRow(admission(), true);

        expect(buttonTexts(wrapper)).toEqual([]);
        expect(wrapper.text()).toContain('Event is over');
        expect(wrapper.text()).toContain(closedSentence);
        // The ticket itself stays reachable.
        expect(wrapper.find('a').text()).toContain('Ticket');
    });

    it('hides take back on a closed event', () => {
        const wrapper = mountRow(
            admission({
                holderUserId: '01HHOLDER',
                holderUsername: 'grace',
                state: 'assigned',
            }),
            true,
        );

        expect(buttonTexts(wrapper)).toEqual([]);
        expect(wrapper.text()).toContain('@grace');
        expect(wrapper.text()).toContain('Event is over');
    });

    it('keeps withdraw, but not copy link or the readable link, for a standing invitation', () => {
        const row = admission({
            invite: {
                intendedEmail: null,
                expiresAt: '2026-10-30T10:00:00+00:00',
                url: 'https://example.test/claim/abc',
            },
        });

        const open = mountRow(row, false);
        const closed = mountRow(row, true);

        expect(buttonTexts(open)).toEqual(['Copy link', 'Withdraw']);
        expect(open.find('input[readonly]').exists()).toBe(true);
        expect(buttonTexts(closed)).toEqual(['Withdraw']);
        expect(closed.find('input[readonly]').exists()).toBe(false);
        expect(closed.text()).not.toContain('valid until');
    });
});
