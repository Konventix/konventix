// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';
import CompetitionPrizesBlock from './CompetitionPrizesBlock.vue';

/**
 * The "Competition prizes" block: the heading (or the competition's name),
 * a link to the competition and the prize showcase — nothing when there is
 * nothing to show.
 */
const global = {
    stubs: {
        Link: { props: ['href'], template: '<a :href="href"><slot /></a>' },
        PrizeShowcase: {
            props: ['prizes', 'sponsors'],
            template: '<div class="showcase">{{ prizes.length }}</div>',
        },
    },
    mocks: { $t: (key: string) => key },
};

const prize = {
    id: 'p1',
    placement: '1. Platz',
    prize: 'Headset',
    description: null,
    imageUrl: null,
    sponsor: null,
};

describe('CompetitionPrizesBlock', () => {
    it('shows the heading, the link and the showcase', () => {
        const wrapper = mount(CompetitionPrizesBlock, {
            props: {
                heading: 'Zu gewinnen',
                competitionName: 'Main Cup',
                competitionUrl: '/events/e/tournaments/main-cup',
                prizes: [prize],
                sponsors: [],
            },
            global,
        });

        expect(wrapper.find('h2').text()).toBe('Zu gewinnen');
        expect(wrapper.find('a').attributes('href')).toBe(
            '/events/e/tournaments/main-cup',
        );
        expect(wrapper.find('.showcase').text()).toBe('1');
    });

    it('falls back to the competition name and omits a missing link', () => {
        const wrapper = mount(CompetitionPrizesBlock, {
            props: {
                heading: null,
                competitionName: 'Main Cup',
                competitionUrl: null,
                prizes: [prize],
                sponsors: [],
            },
            global,
        });

        expect(wrapper.find('h2').text()).toBe('Main Cup');
        expect(wrapper.find('a').exists()).toBe(false);
    });

    it('renders nothing without prizes and sponsors', () => {
        const wrapper = mount(CompetitionPrizesBlock, {
            props: {
                heading: null,
                competitionName: null,
                competitionUrl: null,
                prizes: [],
                sponsors: [],
            },
            global,
        });

        expect(wrapper.find('section').exists()).toBe(false);
    });
});
