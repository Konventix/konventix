// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import { defineComponent, h } from 'vue';
import Show from './Show.vue';

/**
 * #650: a manager whose ticket nobody holds sees the assign prompt with the
 * ticket manager's own row; a holder, or a manager of a held ticket, gets
 * none (`assign` is null). On a closed event the prompt names the status and
 * the row, which then offers no action (ADR-0092, covered by its own test).
 */
vi.mock('@inertiajs/vue3', () => ({
    Head: defineComponent({ render: () => null }),
    Link: defineComponent({
        props: { href: { type: String, default: '' } },
        setup:
            (props, { slots }) =>
            () =>
                h('a', { href: props.href }, slots.default?.()),
    }),
    usePage: () => ({ props: { errors: {} } }),
}));
vi.mock('@/routes/event', () => ({
    calendar: (slug: string) => ({ url: `/events/${slug}/calendar` }),
}));
vi.mock('@/routes/registration/mine', () => ({
    show: (id: string) => ({ url: `/my/registrations/${id}` }),
}));
vi.mock('@/lib/moduleComponents', () => ({
    resolveRegisteredComponent: () => defineComponent({ render: () => null }),
}));
vi.mock('../../../components/TicketEventBand.vue', () => ({
    default: defineComponent({ render: () => h('div') }),
}));
vi.mock('../../../components/TicketHolderBand.vue', () => ({
    default: defineComponent({ render: () => h('div') }),
}));
vi.mock('../../../components/TicketManagerRow.vue', () => ({
    default: defineComponent({
        props: {
            hideTicketLink: { type: Boolean, default: false },
            eventClosed: { type: Boolean, default: false },
        },
        setup: (props) => () =>
            h('li', {
                'data-testid': 'row',
                'data-link': String(props.hideTicketLink),
                'data-closed': String(props.eventClosed),
            }),
    }),
}));

type Manager = Konventix.Admission.Data.TicketManagerData;

function assign(overrides: Partial<Manager> = {}): Manager {
    return {
        registrationId: '01HREG',
        ticketCount: 1,
        holdsOne: false,
        eventClosed: false,
        admissions: [
            {
                id: '01HTICKET',
                role: 'visitor',
                state: 'issued',
                holderUserId: null,
                holderUsername: null,
                isSelf: false,
                checkedIn: false,
                invite: null,
                seat: null,
                locks: [],
            },
        ],
        ...overrides,
    };
}

function mountShow(overrides: Record<string, unknown> = {}) {
    return mount(Show, {
        props: {
            id: '01HTICKET',
            eventId: '01HEVENT',
            eventName: 'Kon Fest',
            eventSlug: null,
            eventStartsAt: null,
            eventEndsAt: null,
            eventTimezone: null,
            venueLabel: null,
            bannerUrl: null,
            bannerAlt: null,
            role: 'visitor',
            state: 'issued',
            validRange: 'All event days',
            holderUsername: null,
            isHolder: false,
            isManager: true,
            checkedIn: false,
            qrSvg: '<svg></svg>',
            doorCode: 'ABCD-1234',
            seat: null,
            registrationId: '01HREG',
            assign: assign(),
            slots: [],
            ...overrides,
        },
        global: { mocks: { $t: (key: string) => key } },
    });
}

describe('tickets/Show, assign prompt', () => {
    it('tells the manager nobody holds the ticket and shows the assign row', () => {
        const wrapper = mountShow();

        expect(wrapper.text()).toContain(
            'This ticket is not assigned to anyone yet',
        );
        expect(wrapper.text()).toContain('Claim it for yourself');
        expect(wrapper.find('#assign').exists()).toBe(true);
        expect(wrapper.find('[data-testid=row]').attributes('data-link')).toBe(
            'true',
        );
    });

    it('shows nothing of it to a holder, or for a held ticket', () => {
        const wrapper = mountShow({
            isHolder: true,
            isManager: false,
            registrationId: null,
            assign: null,
        });

        expect(wrapper.find('#assign').exists()).toBe(false);
        expect(wrapper.text()).not.toContain('not assigned to anyone');
    });

    it('on a closed event gives the row the closing flag and no how-to sentence', () => {
        const wrapper = mountShow({ assign: assign({ eventClosed: true }) });

        expect(
            wrapper.find('[data-testid=row]').attributes('data-closed'),
        ).toBe('true');
        expect(wrapper.text()).not.toContain('Claim it for yourself');
    });
});
