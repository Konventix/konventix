// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, h } from 'vue';
import CheckIn from './CheckIn.vue';

/**
 * F3c (D-RES-04): the desk's check-in list hands the team it has selected to
 * the panels other modules put in the `competition.desk.check-in` slot. It
 * reads nothing of them: it offers "Show seats" only when a panel exists, binds
 * the roster's user ids and names, and renders what the slot names.
 */
vi.mock('laravel-vue-i18n', () => ({
    trans: (key: string) => key,
}));

vi.mock('@/lib/datetime', () => ({
    formatDateTime: (value: string) => value,
}));

vi.mock('@inertiajs/vue3', () => ({
    Head: defineComponent({ render: () => null }),
    Link: defineComponent({
        render() {
            return h('a', this.$slots.default?.());
        },
    }),
    router: { post: vi.fn(), delete: vi.fn() },
}));

vi.mock('@/routes/admin/competitions', () => ({
    desk: (id: string) => ({ url: `/admin/competitions/${id}/desk` }),
    entrants: (id: string) => ({ url: `/admin/competitions/${id}/entrants` }),
}));
vi.mock('@/routes/admin/entrants', () => ({
    checkIn: (id: string) => ({ url: `/admin/entrants/${id}/check-in` }),
}));
vi.mock('@/routes/admin/entrants/check-in', () => ({
    undo: (id: string) => ({ url: `/admin/entrants/${id}/check-in/undo` }),
}));

const panel = vi.hoisted(() => ({
    props: [] as Record<string, unknown>[],
}));

vi.mock('@/lib/moduleComponents', () => ({
    resolveRegisteredComponent: (name: string) =>
        name === 'resources/SeatLocatorPanel'
            ? defineComponent({
                  props: [
                      'eventId',
                      'kind',
                      'surface',
                      'available',
                      'subjectIds',
                      'subjectNames',
                      'heading',
                  ],
                  setup(props) {
                      return () => {
                          panel.props.push({ ...props });

                          return h('div', { 'data-test': 'panel' });
                      };
                  },
              })
            : null,
}));

const slot = {
    module: 'resources',
    component: 'resources/SeatLocatorPanel',
    props: {
        eventId: 'ev1',
        kind: 'user',
        surface: 'competition-desk',
        available: true,
    },
};

const competition = {
    id: 'c1',
    name: 'Main Cup',
    status: 'running',
    checkInMode: 'desk',
    checkInModeLabel: 'Desk',
    requiresEventCheckIn: false,
    checkInOpensMinutesBefore: 30,
    startsAt: null,
    selfServiceOpensAt: null,
    selfServiceIsOpen: false,
};

const entrants = [
    {
        id: 'e1',
        state: 'entered',
        teamName: 'Rocket',
        checkedInAt: null,
        ready: false,
        members: [
            { userId: 'u1', displayName: 'Ana', atTheDoor: true },
            { userId: 'u2', displayName: 'Ben', atTheDoor: true },
        ],
    },
    {
        id: 'e2',
        state: 'checked_in',
        teamName: 'Comet',
        checkedInAt: '2027-05-14T18:00:00+00:00',
        ready: true,
        members: [{ userId: 'u3', displayName: 'Cem', atTheDoor: true }],
    },
];

function mountDesk(
    slots: {
        module: string;
        component: string;
        props: Record<string, unknown>;
    }[] = [slot],
) {
    return mount(CheckIn, {
        props: { competition, entrants, slots },
        global: {
            mocks: {
                $t: (key: string, replace?: Record<string, string>) =>
                    Object.entries(replace ?? {}).reduce(
                        (text, [name, value]) =>
                            text.replace(`:${name}`, value),
                        key,
                    ),
            },
        },
    });
}

const latest = (): Record<string, unknown> => panel.props.at(-1) ?? {};

beforeEach(() => {
    panel.props.length = 0;
});

describe('Competition check-in desk and the seat panel', () => {
    it('hands the panel nobody until a team is selected', () => {
        mountDesk();

        expect(latest()).toMatchObject({
            eventId: 'ev1',
            kind: 'user',
            available: true,
            subjectIds: [],
            subjectNames: {},
            heading: undefined,
        });
    });

    it('hands it the roster of the team whose seats are asked for, named', async () => {
        const wrapper = mountDesk();

        await wrapper.findAll('[data-test="show-seats"]')[0].trigger('click');

        expect(latest()).toMatchObject({
            subjectIds: ['u1', 'u2'],
            subjectNames: { u1: 'Ana', u2: 'Ben' },
            heading: 'Seats of Rocket',
        });
    });

    it('works for a team that is checked in already, and toggles off again', async () => {
        const wrapper = mountDesk();
        const buttons = wrapper.findAll('[data-test="show-seats"]');

        await buttons[1].trigger('click');

        expect(latest().subjectIds).toEqual(['u3']);
        expect(buttons[1].attributes('aria-pressed')).toBe('true');
        expect(buttons[0].attributes('aria-pressed')).toBe('false');

        await buttons[1].trigger('click');

        expect(latest().subjectIds).toEqual([]);
        expect(buttons[1].attributes('aria-pressed')).toBe('false');
    });

    it('names the team on every button, for a screen reader', () => {
        const labels = mountDesk()
            .findAll('[data-test="show-seats"]')
            .map((button) => button.attributes('aria-label'));

        expect(labels).toEqual(['Show seats of Rocket', 'Show seats of Comet']);
    });

    it('offers no button, and renders no panel, when no module fills the slot', () => {
        const wrapper = mountDesk([]);

        expect(wrapper.find('[data-test="show-seats"]').exists()).toBe(false);
        expect(wrapper.find('[data-test="panel"]').exists()).toBe(false);
    });

    it('renders nothing for a slot entry whose component nobody ships, and the page works as before', () => {
        const wrapper = mountDesk([
            { module: 'x', component: 'x/Missing', props: {} },
        ]);

        expect(wrapper.find('[data-test="panel"]').exists()).toBe(false);
        expect(wrapper.text()).toContain('Rocket');
    });
});
