// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import { defineComponent, h } from 'vue';
import Index from './Index.vue';

/**
 * #650: in "Tickets you manage" a ticket nobody holds carries an *Assign*
 * action that leads to the ticket page's assign section (`#assign`). A ticket
 * the server marked not assignable (its event is over, ADR-0092) or one that
 * has a holder shows its status only.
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
}));
vi.mock(
    '@/actions/Konventix/Admission/Http/Controllers/TicketPageController',
    () => ({
        default: {
            show: {
                url: ({ admission }: { admission: string }) =>
                    `/my/tickets/${admission}`,
            },
        },
    }),
);
vi.mock('@/routes/event', () => ({
    show: (slug: string) => ({ url: `/events/${slug}` }),
}));
vi.mock('@/components/Heading.vue', () => ({
    default: defineComponent({ render: () => h('div') }),
}));

type Ticket = Konventix.Admission.Data.MyTicketData;

function ticket(overrides: Partial<Ticket> = {}): Ticket {
    return {
        id: '01HTICKET',
        eventId: '01HEVENT',
        eventName: 'Kon Fest',
        eventSlug: 'kon-fest',
        role: 'visitor',
        state: 'issued',
        holderUsername: null,
        assignable: false,
        serialLabel: null,
        ...overrides,
    };
}

function mountIndex(managed: Ticket[]) {
    return mount(Index, {
        props: { tickets: [], managed },
        global: {
            mocks: { $t: (key: string) => key },
        },
    });
}

function assignLinks(wrapper: ReturnType<typeof mountIndex>) {
    return wrapper.findAll('a').filter((link) => link.text() === 'Assign');
}

describe('tickets/Index, tickets you manage', () => {
    it('offers Assign on an unassigned ticket, pointing at the assign section', () => {
        const wrapper = mountIndex([ticket({ assignable: true })]);
        expect(assignLinks(wrapper)[0]?.attributes('href')).toBe(
            '/my/tickets/01HTICKET#assign',
        );
    });

    it('offers no Assign once the event is over, and still names the status', () => {
        const wrapper = mountIndex([ticket({ assignable: false })]);

        expect(assignLinks(wrapper)).toHaveLength(0);
        expect(wrapper.text()).toContain('Not yet assigned');
    });

    it('offers no Assign on a ticket somebody holds', () => {
        const wrapper = mountIndex([
            ticket({ holderUsername: 'grace', assignable: false }),
        ]);

        expect(assignLinks(wrapper)).toHaveLength(0);
        expect(wrapper.text()).toContain('@grace');
    });
});
