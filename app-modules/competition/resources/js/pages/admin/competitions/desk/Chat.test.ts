// @vitest-environment jsdom
import { flushPromises, mount } from '@vue/test-utils';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, h } from 'vue';
import Chat from './Chat.vue';

/**
 * Spec A7.2: the inbox page. The rooms are filtered Live / Waiting / Unread
 * / All, picking a row opens that room in Community's panel — resolved by
 * its registered name, handed the side names keyed by slot position from 1 —
 * and a waiting game-server result of the open match is worked above it. A
 * ping naming the open room bumps the panel's `refreshKey`.
 */
vi.mock('laravel-vue-i18n', () => ({
    trans: (key: string) => key,
}));

vi.mock('@/lib/datetime', () => ({
    formatTime: () => '10:00',
    formatDateTime: (value: string) => value,
}));

vi.mock('@inertiajs/vue3', () => ({
    Head: defineComponent({ render: () => null }),
    Link: defineComponent({
        render() {
            return h('a', this.$slots.default?.());
        },
    }),
    router: { post: vi.fn() },
}));

const pings = vi.hoisted(() => ({
    handler: null as null | ((ping: unknown) => void),
}));

vi.mock('@laravel/echo-vue', () => ({
    echo: () => {
        const channel = {
            subscribed: () => channel,
            error: () => channel,
            listen: (_event: string, handler: (ping: unknown) => void) => {
                pings.handler = handler;

                return channel;
            },
        };

        return {
            connectionStatus: () => 'connected',
            connector: { onConnectionChange: () => () => undefined },
            private: () => channel,
            leave: () => undefined,
        };
    },
}));

const panelProps = vi.hoisted(() => ({
    latest: null as null | Record<string, unknown>,
}));

vi.mock('@/routes/admin/competitions', () => ({
    desk: (id: string) => ({ url: `/admin/competitions/${id}/desk` }),
    chatData: (id: string) => ({ url: `/admin/competitions/${id}/chat/data` }),
}));

vi.mock('@/lib/moduleComponents', () => ({
    resolveRegisteredComponent: (name: string) =>
        name === 'community/rooms/DeskRoomPanel'
            ? defineComponent({
                  props: ['kind', 'subjectId', 'sideNames', 'refreshKey'],
                  setup(props) {
                      return () => {
                          panelProps.latest = { ...props };

                          return h('div', { 'data-testid': 'panel' });
                      };
                  },
              })
            : null,
}));

vi.mock('../../../../components/admin/desk/ServerResultQueue.vue', () => ({
    default: defineComponent({
        props: ['results'],
        setup: (props) => () =>
            h('div', { 'data-testid': 'queue' }, String(props.results.length)),
    }),
}));

const fetchMock = vi.fn<typeof fetch>();

function room(overrides: Record<string, unknown>) {
    return {
        kind: 'match',
        subjectId: 'm1',
        roomId: 'r1',
        bracket: null,
        round: 1,
        position: 1,
        state: 'scheduled',
        sideNames: ['Alpha', 'Bravo'],
        lastLineAt: null,
        preview: null,
        unread: 0,
        lastAuthorRole: null,
        waitingForDesk: false,
        serverResult: null,
        ...overrides,
    };
}

const inbox = {
    competitionId: 'c1',
    name: 'CS2 Open',
    canRecord: true,
    rooms: [
        room({
            kind: 'competition',
            subjectId: 'c1',
            roomId: 'rc',
            state: 'running',
            sideNames: [],
        }),
        room({
            subjectId: 'm1',
            roomId: 'r1',
            state: 'live',
            waitingForDesk: true,
            position: 1,
        }),
        room({
            subjectId: 'm2',
            roomId: null,
            position: 2,
            serverResult: {
                matchId: 'm2',
                reportId: 'rep',
                bracket: null,
                round: 1,
                position: 2,
                scores: [2, 1],
                reportedAt: 'x',
                escalatedAt: 'y',
            },
        }),
    ],
};

function render() {
    return mount(Chat, {
        props: { inbox } as never,
        global: { mocks: { $t: (key: string) => key } },
    });
}

describe('desk chat inbox page', () => {
    beforeEach(() => {
        vi.stubGlobal('fetch', fetchMock);
        fetchMock.mockReset();
        fetchMock.mockResolvedValue({
            ok: true,
            json: () => Promise.resolve(inbox),
        } as unknown as Response);
        panelProps.latest = null;
        pings.handler = null;
    });

    afterEach(() => {
        vi.unstubAllGlobals();
    });

    it('opens the first room, the competition room, in the panel', () => {
        const wrapper = render();

        expect(panelProps.latest).toMatchObject({
            kind: 'competition',
            subjectId: 'c1',
            sideNames: {},
        });

        wrapper.unmount();
    });

    it('opens a picked match with its side names keyed from slot position 1', async () => {
        const wrapper = render();

        await wrapper.findAll('li button')[1]!.trigger('click');

        expect(panelProps.latest).toMatchObject({
            kind: 'match',
            subjectId: 'm1',
            sideNames: { '1': 'Alpha', '2': 'Bravo' },
        });

        wrapper.unmount();
    });

    it('filters to the rooms waiting for the desk and counts them', async () => {
        const wrapper = render();

        const waiting = wrapper
            .findAll('[role="group"] button')
            .find((button) => button.text().startsWith('Waiting'))!;
        expect(waiting.text()).toContain('(2)');

        await waiting.trigger('click');

        expect(wrapper.findAll('li')).toHaveLength(2);

        wrapper.unmount();
    });

    it("works the open match's waiting game-server result above the room", async () => {
        const wrapper = render();

        expect(wrapper.find('[data-testid="queue"]').exists()).toBe(false);

        await wrapper.findAll('li button')[2]!.trigger('click');

        expect(wrapper.get('[data-testid="queue"]').text()).toBe('1');

        wrapper.unmount();
    });

    it("bumps the panel's refresh key when a ping names the open room, and not for another", async () => {
        const wrapper = render();
        await wrapper.findAll('li button')[1]!.trigger('click');
        const before = panelProps.latest!.refreshKey as number;

        pings.handler?.({
            roomId: 'r9',
            kind: 'match',
            subjectId: 'm9',
            at: 'x',
        });
        await flushPromises();
        expect(panelProps.latest!.refreshKey).toBe(before);

        pings.handler?.({
            roomId: 'r1',
            kind: 'match',
            subjectId: 'm1',
            at: 'x',
        });
        await flushPromises();
        expect(panelProps.latest!.refreshKey).toBe(before + 1);

        wrapper.unmount();
    });

    it('says so when a filter matches no room', async () => {
        const wrapper = render();

        const unread = wrapper
            .findAll('[role="group"] button')
            .find((button) => button.text().startsWith('Unread'))!;
        await unread.trigger('click');

        expect(wrapper.findAll('li')).toHaveLength(0);
        expect(wrapper.text()).toContain('No room matches this filter.');

        wrapper.unmount();
    });
});
