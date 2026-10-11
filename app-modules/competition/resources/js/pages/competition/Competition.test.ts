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
    Link: { render: () => null },
    usePoll: () => ({ start: vi.fn(), stop: vi.fn() }),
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
    };
}

function render(chat: unknown[]) {
    return mount(Competition, {
        props: { page: pageProps() as never, chat: chat as never },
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
