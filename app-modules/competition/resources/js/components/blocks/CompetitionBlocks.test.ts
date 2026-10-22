// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { nextTick } from 'vue';
import CompetitionCountdownBlock from './CompetitionCountdownBlock.vue';
import CompetitionListBlock from './CompetitionListBlock.vue';
import CompetitionParticipantsBlock from './CompetitionParticipantsBlock.vue';
import CompetitionWidgetBlock from './CompetitionWidgetBlock.vue';

vi.mock('../public/eventTime', () => ({
    formatEventDateTime: (value: string | null, timezone: string | null) =>
        `${value}@${timezone}`,
}));

/**
 * The four Competition page blocks (D-CMP-46): the list and the widget share a
 * card, the countdown has an after-state, the participant list prints handles.
 * Dates are mocked: the formatting is the shared helper's own test.
 */
const global = {
    stubs: {
        Link: { props: ['href'], template: '<a :href="href"><slot /></a>' },
    },
    mocks: {
        $t: (key: string, params?: Record<string, string>) =>
            params
                ? Object.entries(params).reduce(
                      (text, [name, value]) => text.replace(`:${name}`, value),
                      key,
                  )
                : key,
        $tChoice: (key: string, count: number) => `${key}#${count}`,
    },
};

type Card = Konventix.Competition.Data.Blocks.CompetitionCardData;

function card(overrides: Partial<Card> = {}): Card {
    return {
        slug: 'main-cup',
        name: 'Main Cup',
        url: '/events/e/tournaments/main-cup',
        disciplineName: 'Rocket Cars',
        teamSize: 2,
        format: 'single_elimination',
        state: 'open',
        entrants: 3,
        maxEntrants: 8,
        signupOpensAt: '2026-10-01T10:00:00+00:00',
        signupClosesAt: '2026-11-01T10:00:00+00:00',
        startsAt: '2026-11-20T10:00:00+00:00',
        ...overrides,
    };
}

describe('CompetitionListBlock', () => {
    const base = {
        found: true,
        heading: 'Turniere',
        eventName: 'SXLan',
        eventUrl: '/events/e/tournaments',
        timezone: 'Europe/Berlin',
        competitions: [
            card(),
            card({
                slug: 'side',
                name: 'Side Bracket',
                url: '/events/e/tournaments/side',
                state: 'full',
                entrants: 8,
            }),
            card({
                slug: 'late',
                name: 'Late Cup',
                url: '/events/e/tournaments/late',
                state: 'closed',
                maxEntrants: null,
                signupClosesAt: null,
                startsAt: null,
            }),
        ],
    };

    it('lists every competition with its state, its utilisation and a button to its page', () => {
        const wrapper = mount(CompetitionListBlock, { props: base, global });

        expect(wrapper.get('h2').text()).toBe('Turniere');
        expect(wrapper.get('h2 + a, div a').attributes('href')).toBe(
            '/events/e/tournaments',
        );

        const cards = wrapper.findAll('article');
        expect(cards).toHaveLength(3);

        expect(cards[0].get('h3').text()).toBe('Main Cup');
        expect(cards[0].text()).toContain('Signup open');
        expect(cards[0].text()).toContain(
            ':count / :max teams'.replace(':count', '3').replace(':max', '8'),
        );
        expect(cards[0].text()).toContain(
            '2026-11-01T10:00:00+00:00@Europe/Berlin',
        );
        expect(cards[0].get('a').attributes('href')).toBe(
            '/events/e/tournaments/main-cup',
        );
        expect(cards[0].get('a').text()).toContain(
            'Sign up for this tournament',
        );
        // The button says which tournament it is for, to a screen reader.
        expect(cards[0].get('a .sr-only').text()).toContain('Main Cup');

        expect(cards[1].text()).toContain('Full');
        expect(cards[1].get('a').text()).toContain('To the tournament');
        expect(cards[1].get('a').text()).not.toContain('Sign up');

        expect(cards[2].text()).toContain('Signup closed');
        // A closed signup does not print a close, and no limit prints the count alone.
        expect(cards[2].text()).not.toContain('Signup closes');
        expect(cards[2].text()).toContain(
            '{1} :count team|[0,*] :count teams#3',
        );
        expect(cards[2].text()).not.toContain('Starts');
    });

    it('says when a signup is not open yet and when it opens', () => {
        const wrapper = mount(CompetitionListBlock, {
            props: {
                ...base,
                competitions: [card({ state: 'upcoming' })],
            },
            global,
        });

        expect(wrapper.text()).toContain('Signup not open yet');
        expect(wrapper.text()).toContain('Signup opens');
        expect(wrapper.text()).toContain(
            '2026-10-01T10:00:00+00:00@Europe/Berlin',
        );
        expect(wrapper.text()).not.toContain('Signup closes');
        expect(wrapper.text()).not.toContain('Sign up for');
    });

    it('renders nothing for an event it may not show, or one without competitions', () => {
        expect(
            mount(CompetitionListBlock, {
                props: { ...base, found: false, competitions: [] },
                global,
            })
                .find('section')
                .exists(),
        ).toBe(false);
        expect(
            mount(CompetitionListBlock, {
                props: { ...base, competitions: [] },
                global,
            })
                .find('section')
                .exists(),
        ).toBe(false);
    });

    it('falls back to the event name for a missing heading', () => {
        const wrapper = mount(CompetitionListBlock, {
            props: { ...base, heading: null },
            global,
        });

        expect(wrapper.get('h2').text()).toBe('SXLan');
    });
});

describe('CompetitionWidgetBlock', () => {
    const props = {
        found: true,
        heading: 'Main Cup',
        eventName: 'SXLan',
        timezone: 'Europe/Berlin',
        competition: card(),
    };

    it('shows one competition under its own name once', () => {
        const wrapper = mount(CompetitionWidgetBlock, { props, global });

        expect(wrapper.get('h2').text()).toBe('Main Cup');
        // The heading is the name: the card does not print it again.
        expect(wrapper.find('h3').exists()).toBe(false);
        expect(wrapper.text()).toContain('Rocket Cars');
        expect(wrapper.text()).toContain('Sign up for this tournament');
    });

    it("keeps the competition's name in the card under a custom heading", () => {
        const wrapper = mount(CompetitionWidgetBlock, {
            props: { ...props, heading: 'Join the cup!' },
            global,
        });

        expect(wrapper.get('h2').text()).toBe('Join the cup!');
        expect(wrapper.get('h3').text()).toBe('Main Cup');
    });

    it('renders nothing without a competition to show', () => {
        const wrapper = mount(CompetitionWidgetBlock, {
            props: { ...props, found: false, heading: null, competition: null },
            global,
        });

        expect(wrapper.find('section').exists()).toBe(false);
    });
});

describe('CompetitionCountdownBlock', () => {
    const NOW = new Date('2026-10-31T10:00:00Z');
    const props = {
        found: true,
        label: 'Anmeldeschluss in',
        eventName: 'SXLan',
        timezone: 'Europe/Berlin',
        competition: card({ signupClosesAt: '2026-10-31T10:00:02Z' }),
    };

    beforeEach(() => {
        vi.useFakeTimers();
        vi.setSystemTime(NOW);
    });

    afterEach(() => {
        vi.useRealTimers();
    });

    it('counts down to the signup close under the label, with the competition and the close named', () => {
        const wrapper = mount(CompetitionCountdownBlock, { props, global });

        expect(wrapper.find('[role="timer"]').exists()).toBe(true);
        expect(wrapper.text()).toContain('Anmeldeschluss in');
        expect(wrapper.get('a').text()).toBe('Main Cup');
        expect(wrapper.text()).toContain('Signup closes');
        expect(wrapper.text()).toContain('2026-10-31T10:00:02Z@Europe/Berlin');
    });

    it('turns into "Signup closed" when the close passes while the page is open', async () => {
        const wrapper = mount(CompetitionCountdownBlock, { props, global });

        expect(wrapper.find('[role="timer"]').exists()).toBe(true);
        expect(wrapper.get('[role="status"]').text()).toBe('');

        vi.advanceTimersByTime(3_000);
        await nextTick();

        expect(wrapper.find('[role="timer"]').exists()).toBe(false);
        expect(wrapper.get('[role="status"]').text()).toBe('Signup closed');
    });

    it('shows a sentence and no timer for a signup the server says is closed', () => {
        for (const [state, text] of [
            ['closed', 'Signup closed'],
            ['running', 'Running'],
            ['finished', 'Finished'],
            ['cancelled', 'Called off'],
        ] as const) {
            const wrapper = mount(CompetitionCountdownBlock, {
                props: { ...props, competition: card({ state }) },
                global,
            });

            expect(wrapper.find('[role="timer"]').exists()).toBe(false);
            expect(wrapper.text()).toContain(text);
            // The label is about counting down, so it goes with the timer.
            expect(wrapper.text()).not.toContain('Anmeldeschluss in');
        }
    });

    it('counts a full competition down too, and says it is full', () => {
        const wrapper = mount(CompetitionCountdownBlock, {
            props: {
                ...props,
                competition: card({
                    state: 'full',
                    signupClosesAt: '2026-10-31T10:00:02Z',
                }),
            },
            global,
        });

        expect(wrapper.find('[role="timer"]').exists()).toBe(true);
        expect(wrapper.text()).toContain('Full');
    });

    it('says when a signup that is not open yet opens, and has no timer', () => {
        const wrapper = mount(CompetitionCountdownBlock, {
            props: {
                ...props,
                competition: card({
                    state: 'upcoming',
                    signupOpensAt: '2026-11-05T10:00:00Z',
                }),
            },
            global,
        });

        expect(wrapper.find('[role="timer"]').exists()).toBe(false);
        expect(wrapper.text()).toContain('Signup opens');
        expect(wrapper.text()).toContain('2026-11-05T10:00:00Z@Europe/Berlin');
    });

    it('says the signup is open when the organizer set no close', () => {
        const wrapper = mount(CompetitionCountdownBlock, {
            props: {
                ...props,
                competition: card({ state: 'open', signupClosesAt: null }),
            },
            global,
        });

        expect(wrapper.find('[role="timer"]').exists()).toBe(false);
        expect(wrapper.text()).toContain('Signup open');
    });

    it('renders nothing for a competition it may not show', () => {
        const wrapper = mount(CompetitionCountdownBlock, {
            props: { ...props, found: false, competition: null },
            global,
        });

        expect(wrapper.find('section').exists()).toBe(false);
    });
});

describe('CompetitionParticipantsBlock', () => {
    const props = {
        found: true,
        heading: 'Who is in',
        competitionName: 'Main Cup',
        competitionUrl: '/events/e/tournaments/main-cup',
        teamSize: 2,
        entrants: 2,
        maxEntrants: 8,
        showMembers: true,
        teams: [
            {
                name: 'Rocket Rascals',
                incomplete: false,
                members: [
                    { username: 'zaphod', profileUrl: null },
                    { username: 'trillian', profileUrl: '/u/trillian' },
                ],
            },
            {
                name: 'Half Full',
                incomplete: true,
                members: [{ username: null, profileUrl: null }],
            },
        ],
        more: 0,
    };

    it('lists the teams with their players as handles, linked where there is a profile', () => {
        const wrapper = mount(CompetitionParticipantsBlock, { props, global });

        expect(wrapper.get('h2').text()).toBe('Who is in');
        expect(wrapper.text()).toContain(
            ':count / :max teams'.replace(':count', '2').replace(':max', '8'),
        );

        const teams = wrapper.findAll('section > ul > li');
        expect(teams).toHaveLength(2);
        expect(teams[0].text()).toContain('Rocket Rascals');
        expect(teams[0].text()).toContain('@zaphod');
        expect(teams[0].find('a[href="/u/trillian"]').text()).toBe('@trillian');
        expect(teams[0].find('a[href="/u/zaphod"]').exists()).toBe(false);
        expect(teams[0].text()).not.toContain('not complete yet');

        // A short roster says so; a player without a handle is a neutral "Player".
        expect(teams[1].text()).toContain('not complete yet');
        expect(teams[1].text()).toContain('Player');
        expect(teams[1].text()).not.toContain('@');
    });

    it('lists team names only when the organizer switched the players off', () => {
        const wrapper = mount(CompetitionParticipantsBlock, {
            props: {
                ...props,
                showMembers: false,
                teams: props.teams.map((team) => ({ ...team, members: [] })),
            },
            global,
        });

        expect(wrapper.text()).toContain('Rocket Rascals');
        expect(wrapper.text()).not.toContain('@');
        expect(wrapper.find('li li').exists()).toBe(false);
    });

    it('says how many teams the page has beyond the cap and links to it', () => {
        const wrapper = mount(CompetitionParticipantsBlock, {
            props: { ...props, more: 12 },
            global,
        });

        expect(wrapper.text()).toContain(
            '…and :count more teams on the tournament page.#12',
        );
        expect(
            wrapper.find('a[href="/events/e/tournaments/main-cup"]').exists(),
        ).toBe(true);
    });

    it('says nobody has signed up yet, and renders nothing for a competition it may not show', () => {
        const empty = mount(CompetitionParticipantsBlock, {
            props: { ...props, teams: [], entrants: 0 },
            global,
        });

        expect(empty.text()).toContain('No team signed up yet.');
        expect(empty.find('section > ul').exists()).toBe(false);

        const hidden = mount(CompetitionParticipantsBlock, {
            props: { ...props, found: false, teams: [] },
            global,
        });

        expect(hidden.find('section').exists()).toBe(false);
    });
});
