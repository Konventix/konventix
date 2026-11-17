// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import { defineComponent, h } from 'vue';
import RowTicketsPanel from './RowTicketsPanel.vue';

/**
 * #613 (ADR-0090 §7.4): the Row tickets tab — one card per row ticket with
 * the row, the figures, the status in words and every ticket; the organiser's
 * actions only with `book-on-behalf`; a tap on a place of a row ticket's row
 * opens the row-mode dialog with that place.
 */
vi.mock('laravel-vue-i18n', () => ({
    trans: (key: string, replacements: Record<string, string> = {}) =>
        Object.entries(replacements).reduce(
            (text, [name, value]) => text.replace(`:${name}`, value),
            key,
        ),
    transChoice: (
        key: string,
        count: number,
        replacements: Record<string, string> = {},
    ) =>
        Object.entries(replacements).reduce(
            (text, [name, value]) => text.replace(`:${name}`, value),
            key.split('|')[count === 1 ? 0 : 1].replace(/^\S+ /, ''),
        ),
}));

const dialog = vi.hoisted(() => ({ props: [] as Record<string, unknown>[] }));

const PlaceClaimDialog = defineComponent({
    props: {
        open: Boolean,
        claim: Object,
        canRelease: Boolean,
        prefillPlaceId: String,
        rowMode: Boolean,
    },
    setup(props) {
        return () => {
            dialog.props.push({ ...props });

            return h('div');
        };
    },
});

const EventPlanEmbed = defineComponent({
    props: ['eventId', 'surface'],
    setup(_props, { slots, expose }) {
        expose({ refreshOccupancy: () => Promise.resolve() });

        return () =>
            h(
                'div',
                { 'data-test': 'plan' },
                slots['place-actions']?.({
                    place: { id: 'p3' },
                    occupancy: {
                        state: 'unavailable',
                        registrationId: 'r1',
                        seatRow: { claimId: 'c1' },
                    },
                }),
            );
    },
});

type RowTicket = Konventix.Resources.Data.RowTicketData;

const clan: RowTicket = {
    claimId: 'c1',
    registrationId: 'r1',
    registrationUrl: null,
    buyerName: 'Berta',
    buyerUsername: null,
    seatRowId: 'row-1',
    rowLabel: 'Reihe 3',
    groupName: 'Clan XY',
    groupsOnly: true,
    people: 2,
    seatCount: 4,
    picked: 1,
    status: 'seated',
    holdExpiresAt: null,
    dueOn: null,
    overdue: false,
    tickets: [
        {
            admissionId: 'a1',
            number: 1,
            holderName: 'Anna',
            holderUsername: null,
            placeId: 'p1',
            placeRef: 'A-01',
            bookingId: 'b1',
        },
        {
            admissionId: 'a2',
            number: 2,
            holderName: null,
            holderUsername: null,
            placeId: null,
            placeRef: null,
            bookingId: null,
        },
    ],
};

function mountPanel(props: Record<string, unknown> = {}) {
    return mount(RowTicketsPanel, {
        props: {
            eventId: 'ev1',
            rowTickets: [clan],
            canPlace: true,
            canRelease: false,
            ...props,
        },
        global: {
            mocks: {
                $t: (key: string, replacements: Record<string, string> = {}) =>
                    Object.entries(replacements).reduce(
                        (text, [name, value]) =>
                            text.replace(`:${name}`, value),
                        key,
                    ),
            },
            stubs: {
                PlaceClaimDialog,
                EventPlanEmbed,
                RowMoveDialog: true,
                RowSwapDialog: true,
                TextLink: true,
                RowGroupNameForm: defineComponent({
                    props: ['url', 'groupName', 'canEdit', 'scope'],
                    setup(props) {
                        return () =>
                            h(
                                'p',
                                { 'data-test': 'group-name-form' },
                                `${props.url}|${props.groupName}`,
                            );
                    },
                }),
            },
        },
    });
}

describe('RowTicketsPanel', () => {
    it('shows the row, the group, the figures and every ticket with its holder and seat', () => {
        const card = mountPanel().get('[data-test="row-ticket"]');

        expect(card.text()).toContain('Reihe 3');
        expect(card.text()).toContain('Clan XY');
        expect(card.text()).toContain('2 people · 4 seats');
        expect(card.text()).toContain('Groups only');
        expect(card.text()).toContain('Anna');
        expect(card.text()).toContain('A-01');
        expect(card.text()).toContain('Not handed out');
    });

    it('says a row ticket without a row in words', () => {
        const wrapper = mountPanel({
            rowTickets: [
                {
                    ...clan,
                    status: 'without_row',
                    seatRowId: null,
                    rowLabel: null,
                },
            ],
        });

        expect(wrapper.get('[data-test="row-ticket-status"]').text()).toContain(
            'No row',
        );
    });

    it("offers the organiser's actions only with book-on-behalf", () => {
        expect(
            mountPanel().find('[data-test="row-ticket-move"]').exists(),
        ).toBe(true);
        expect(
            mountPanel({ canPlace: false })
                .find('[data-test="row-ticket-move"]')
                .exists(),
        ).toBe(false);
    });

    it('opens the row-mode dialog with a tapped place of the row', async () => {
        const wrapper = mountPanel();

        await wrapper.get('[data-test="seat-holder-here"]').trigger('click');

        expect(dialog.props.at(-1)).toMatchObject({
            open: true,
            rowMode: true,
            prefillPlaceId: 'p3',
            claim: { id: 'c1' },
        });
    });

    it("lets the organiser edit or clear the group name through #615's endpoint", () => {
        const form = mountPanel().get('[data-test="group-name-form"]');

        // Wayfinder is stubbed under vitest (vitest.config.ts): the URL is the server's to name.
        expect(form.text()).toContain('Clan XY');
        expect(
            mountPanel({ canPlace: false })
                .find('[data-test="group-name-form"]')
                .exists(),
        ).toBe(false);
    });
});
