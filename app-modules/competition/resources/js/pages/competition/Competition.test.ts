// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, h } from 'vue';
import Competition from './Competition.vue';

/**
 * Spec A6/S15-17: the Chat tab exists only for readers, survives an empty
 * chat, and a link to `#chat` opens it.
 */
vi.mock('@inertiajs/vue3', () => ({
    Head: { render: () => null },
    Link: defineComponent({
        props: { href: { type: String, default: '' } },
        setup(props, { slots }) {
            return () => h('a', { href: props.href }, slots.default?.());
        },
    }),
    usePoll: () => ({ start: vi.fn(), stop: vi.fn() }),
}));

vi.mock('@/routes/competition', () => ({
    page: (_args: unknown, options?: { query?: { stage?: string } }) => ({
        url: `/c?stage=${options?.query?.stage ?? ''}`,
    }),
}));

vi.mock('@/routes/competition/event', () => ({
    tournaments: () => ({ url: '/t' }),
}));

vi.mock('@/lib/moduleComponents', () => ({
    resolveRegisteredComponent: (name: string) =>
        name === 'community/rooms/RoomPanel'
            ? defineComponent({
                  render: () => h('section', { id: 'chat' }, 'panel'),
              })
            : null,
}));

const stubs = {
    Heading: true,
    EntryPanel: true,
    BracketView: true,
    ScheduleList: true,
    ScoreEntryForm: true,
    Standings: true,
    FieldList: true,
    PrizeShowcase: true,
};

function pageProps() {
    return {
        event: { slug: 'e', name: 'Event', timezone: 'UTC' },
        competition: {
            name: 'Cup',
            slug: 'cup',
            disciplineName: 'CS2',
            teamSize: 5,
            format: 'single_elimination',
            status: 'running',
            entrants: 2,
            maxEntrants: null,
            startsAt: null,
            descriptionHtml: null,
            rulesHtml: null,
        },
        viewer: { enteredTeamName: null },
        bracket: null,
        standings: [],
        teams: [],
        interested: [],
        prizes: [],
        sponsors: [],
        pollSeconds: null,
        stages: [] as unknown[],
        stageId: null as string | null,
    };
}

function render(chat: unknown[], page: Record<string, unknown> = {}) {
    return mount(Competition, {
        props: {
            page: { ...pageProps(), ...page } as never,
            chat: chat as never,
        },
        global: {
            stubs,
            mocks: {
                $t: (key: string) => key,
                $tChoice: (key: string) => key,
                $page: { props: { contentLocale: 'en', locale: 'en' } },
            },
        },
    });
}

const slot = {
    module: 'community',
    component: 'community/rooms/RoomPanel',
    props: {},
};

describe('Competition page Chat tab', () => {
    afterEach(() => {
        window.location.hash = '';
    });

    it('has no tab strip and no chat panel without a chat slot', () => {
        const wrapper = render([]);

        expect(wrapper.find('[role="tablist"]').exists()).toBe(false);
        expect(wrapper.find('#competition-panel-chat').exists()).toBe(false);
    });

    it('shows the tabs for a reader and switches to the chat', async () => {
        const wrapper = render([slot]);

        expect(wrapper.findAll('[role="tab"]')).toHaveLength(2);
        expect(
            wrapper.find('#competition-panel-chat').attributes('style'),
        ).toContain('display: none');

        await wrapper.find('#competition-tab-chat').trigger('click');

        expect(
            wrapper.find('#competition-tab-chat').attributes('aria-selected'),
        ).toBe('true');
        expect(
            wrapper.find('#competition-panel-overview').attributes('style'),
        ).toContain('display: none');
        expect(
            wrapper.find('#competition-panel-chat').attributes('style') ?? '',
        ).not.toContain('display: none');
    });

    it('opens the chat tab for a #chat link', async () => {
        window.location.hash = '#chat';
        const wrapper = render([slot]);
        await wrapper.vm.$nextTick();
        await wrapper.vm.$nextTick();

        expect(
            wrapper.find('#competition-tab-chat').attributes('aria-selected'),
        ).toBe('true');
    });
    it('mounts the chat panel only when the tab is first selected', async () => {
        const wrapper = render([slot]);

        expect(wrapper.find('section#chat').exists()).toBe(false);

        await wrapper.find('#competition-tab-chat').trigger('click');
        expect(wrapper.find('section#chat').exists()).toBe(true);

        await wrapper.find('#competition-tab-overview').trigger('click');
        expect(wrapper.find('section#chat').exists()).toBe(true);
    });

    it('mounts the panel for a #chat link', async () => {
        window.location.hash = '#chat';
        const wrapper = render([slot]);
        await wrapper.vm.$nextTick();
        await wrapper.vm.$nextTick();

        expect(wrapper.find('section#chat').exists()).toBe(true);
    });

    it('shows the overview again when the reader loses access on the chat tab', async () => {
        const wrapper = render([slot]);
        await wrapper.find('#competition-tab-chat').trigger('click');

        await wrapper.setProps({ chat: [] });

        expect(wrapper.find('[role="tablist"]').exists()).toBe(false);
        expect(
            wrapper.find('#competition-panel-overview').attributes('style') ??
                '',
        ).not.toContain('display: none');
    });
});

describe('Competition page stage switcher', () => {
    const stages = [
        {
            id: 's1',
            name: 'Groups',
            format: 'group_stage',
            sequence: 1,
            current: false,
            started: true,
        },
        {
            id: 's2',
            name: 'Playoffs',
            format: 'single_elimination',
            sequence: 2,
            current: true,
            started: true,
        },
        {
            id: 's3',
            name: 'Final',
            format: 'single_elimination',
            sequence: 3,
            current: false,
            started: false,
        },
    ];

    it('has no switcher for a single stage', () => {
        const wrapper = render([], {
            stages: stages.slice(0, 1),
            stageId: 's1',
        });

        expect(wrapper.find('[data-testid="stage-switcher"]').exists()).toBe(
            false,
        );
    });

    it('lists every stage, marks the shown one and the running one, and links by stage', () => {
        const wrapper = render([], { stages, stageId: 's2' });
        const links = wrapper.findAll('[data-testid="stage-switcher"] a');

        expect(links.map((link) => link.attributes('href'))).toEqual([
            '/c?stage=s1',
            '/c?stage=s2',
            '/c?stage=s3',
        ]);
        expect(links[1].attributes('aria-current')).toBe('page');
        expect(links[0].attributes('aria-current')).toBeUndefined();
        expect(links[1].text()).toContain('running');
        expect(links[2].text()).toContain('not started');
    });
});
