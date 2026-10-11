// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';
import PrizeShowcase from './PrizeShowcase.vue';

/**
 * Competition sponsors and prizes design §5: prize cards in order, the
 * sponsor only when one is visible, a "Sponsored by" row, and nothing at
 * all when there is nothing to show.
 */
const global = {
    stubs: {
        SponsorLogo: {
            props: ['sponsor', 'sizeClass'],
            template: '<span class="logo">{{ sponsor.name }}</span>',
        },
    },
    mocks: { $t: (key: string) => key },
};

const sponsor = {
    id: 's1',
    name: 'Hexatech',
    url: 'https://hexatech.example',
    logoUrl: 'https://cdn.test/s1.png',
    logoDarkUrl: null,
};

function prize(overrides: Record<string, unknown> = {}) {
    return {
        id: 'p1',
        placement: '1. Platz',
        prize: '50 € Gutschein',
        description: null,
        imageUrl: null,
        sponsor: null,
        ...overrides,
    };
}

describe('PrizeShowcase', () => {
    it('renders nothing without prizes and sponsors', () => {
        const wrapper = mount(PrizeShowcase, {
            props: { prizes: [], sponsors: [] },
            global,
        });

        expect(wrapper.find('section').exists()).toBe(false);
    });

    it('shows each prize in order and its sponsor only when there is one', () => {
        const wrapper = mount(PrizeShowcase, {
            props: {
                prizes: [
                    prize({ sponsor }),
                    prize({
                        id: 'p2',
                        placement: 'Platz 2–4',
                        prize: 'Mauspad',
                    }),
                ] as never,
                sponsors: [],
            },
            global,
        });

        const cards = wrapper.findAll('li');

        expect(cards.map((card) => card.text())).toEqual([
            expect.stringContaining('1. Platz'),
            expect.stringContaining('Platz 2–4'),
        ]);
        expect(cards[0].text()).toContain('Provided by');
        expect(cards[0].find('.logo').text()).toBe('Hexatech');
        expect(cards[1].text()).not.toContain('Provided by');
    });

    it('shows the sponsor row without prizes', () => {
        const wrapper = mount(PrizeShowcase, {
            props: { prizes: [], sponsors: [sponsor] as never },
            global,
        });

        expect(wrapper.text()).toContain('Sponsored by');
        expect(wrapper.text()).not.toContain('Prizes');
        expect(wrapper.find('.logo').text()).toBe('Hexatech');
    });

    it('keeps one long unbroken string inside its card and labels the picture', () => {
        const wrapper = mount(PrizeShowcase, {
            props: {
                prizes: [
                    prize({
                        placement: 'x'.repeat(80),
                        prize: 'Gutschein-'.repeat(20),
                        description: 'y'.repeat(120),
                        imageUrl: 'https://cdn.test/p.png',
                    }),
                ],
                sponsors: [],
            },
            global,
        });

        const card = wrapper.find('li');

        expect(card.classes()).toEqual(
            expect.arrayContaining(['min-w-0', 'break-words']),
        );
        expect(wrapper.find('ol').classes()).toContain(
            'grid-cols-[minmax(0,1fr)]',
        );
        expect(wrapper.find('span').classes()).toEqual(
            expect.arrayContaining(['max-w-full', 'break-words']),
        );
        expect(wrapper.find('img').attributes('alt')).toBe(
            'Gutschein-'.repeat(20),
        );
    });
});
