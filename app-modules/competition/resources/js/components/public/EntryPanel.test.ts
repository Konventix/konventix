// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { reactive } from 'vue';

/**
 * D-CMP-49: a booking's tickets have no holder until somebody is named on
 * them. A signed-in viewer without a ticket of their own who bought one that
 * nobody is named on is offered "Dieses Ticket mir zuweisen", which posts to
 * Admission's own `admission.holder.store`; Admission's refusal comes back
 * as the `holder` error beside the button.
 */
const post = vi.fn();
const page = reactive<{ props: { errors: Record<string, string> } }>({
    props: { errors: {} },
});

vi.mock('@inertiajs/vue3', () => ({
    Link: { render: () => null },
    router: { post: (...args: unknown[]) => post(...args), delete: vi.fn() },
    useForm: (data: Record<string, unknown>) =>
        reactive({ ...data, errors: {}, processing: false, post: vi.fn() }),
    usePage: () => page,
}));

vi.mock('@/routes', () => ({ login: () => ({ url: '/login' }) }));
vi.mock('@/routes/admission/holder', () => ({
    store: (admission: string) => ({
        url: `/my/admissions/${admission}/holder`,
    }),
}));
vi.mock('@/routes/competition/entries', () => ({
    store: () => ({ url: '/entries' }),
}));
vi.mock('@/routes/competition/interest', () => ({
    store: () => ({ url: '/interest' }),
    destroy: () => ({ url: '/interest' }),
}));
vi.mock('@/routes/competition/my', () => ({
    join: () => ({ url: '/my/tournaments/join' }),
}));
vi.mock('@/routes/competition/my/teams', () => ({
    store: () => ({ url: '/my/tournaments/teams' }),
}));
vi.mock('@/routes/linked-accounts', () => ({
    edit: () => ({ url: '/settings/linked-accounts' }),
}));

const { default: EntryPanel } = await import('./EntryPanel.vue');

function viewer(overrides: Record<string, unknown> = {}) {
    return {
        signedIn: true,
        eligible: false,
        enteredTeamName: null,
        enterableTeams: [],
        interested: false,
        canSubmitScore: false,
        missingLinkedAccount: false,
        entrantId: null,
        unnamedTicketId: null,
        ...overrides,
    };
}

function render(viewerProps: Record<string, unknown>) {
    return mount(EntryPanel, {
        props: {
            event: { id: 'event', slug: 'e', name: 'Event' } as never,
            competition: {
                id: 'competition',
                teamSize: 1,
                signupOpen: true,
                status: 'published',
                requiredLinkedAccount: null,
            } as never,
            viewer: viewer(viewerProps) as never,
        },
        global: {
            mocks: { $t: (key: string) => key },
        },
    });
}

function assignButton(wrapper: ReturnType<typeof render>) {
    return wrapper
        .findAll('button')
        .find((button) => button.text() === 'Assign this ticket to me');
}

describe('EntryPanel: an unnamed ticket of the viewer (D-CMP-49)', () => {
    beforeEach(() => {
        post.mockReset();
        page.props.errors = {};
    });

    it('offers to put the viewer on the ticket they bought, through Admission', async () => {
        const wrapper = render({ unnamedTicketId: '01TICKET' });
        const button = assignButton(wrapper);

        expect(button).toBeDefined();
        expect(button?.attributes('aria-describedby')).toBe(
            'unnamed-ticket-hint',
        );

        await button?.trigger('click');

        expect(post).toHaveBeenCalledTimes(1);
        expect(post.mock.calls[0][0]).toBe('/my/admissions/01TICKET/holder');
    });

    it("shows Admission's refusal beside the button", () => {
        page.props.errors = { holder: 'Somebody is named on it already.' };
        const wrapper = render({ unnamedTicketId: '01TICKET' });

        expect(wrapper.text()).toContain('Somebody is named on it already.');
        expect(assignButton(wrapper)?.attributes('aria-describedby')).toBe(
            'unnamed-ticket-hint unnamed-ticket-error',
        );
    });

    it('offers nothing without such a ticket, or to a viewer who may play', () => {
        expect(assignButton(render({}))).toBeUndefined();
        expect(
            assignButton(render({ eligible: true, unnamedTicketId: null })),
        ).toBeUndefined();
    });
});
