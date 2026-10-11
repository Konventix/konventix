// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';
import PrizesCard from './PrizesCard.vue';

/**
 * The live hub's Prizes card: each competition with its compact prize list.
 * A long unbroken placement must wrap inside the card (the #453 class of
 * bug at 360 px), so the pill carries the wrapping classes.
 */
const global = {
    stubs: {
        Link: { props: ['href'], template: '<a :href="href"><slot /></a>' },
        SponsorLogo: {
            props: ['sponsor', 'sizeClass'],
            template: '<span class="logo">{{ sponsor.name }}</span>',
        },
    },
};

const sponsor = {
    id: 's1',
    name: 'Hexatech',
    url: null,
    logoUrl: 'https://cdn.test/s1.png',
    logoDarkUrl: null,
};

const competitions = [
    {
        name: 'Main Cup',
        url: '/events/e/tournaments/main-cup',
        prizes: [
            {
                id: 'p1',
                placement:
                    'Platz-2-bis-4-Gesamtwertung-Teamwertung-Sonderpreis',
                prize: '50 € Gutschein',
                sponsor,
            },
            {
                id: 'p2',
                placement: '1. Platz',
                prize: 'Headset',
                sponsor: null,
            },
        ],
    },
    { name: 'Side Cup', url: null, prizes: [] },
];

describe('PrizesCard', () => {
    it('renders the competitions, their prizes and the sponsor logo', () => {
        const wrapper = mount(PrizesCard, {
            props: { competitions } as never,
            global,
        });

        expect(wrapper.find('a').attributes('href')).toBe(
            '/events/e/tournaments/main-cup',
        );
        expect(wrapper.text()).toContain('Main Cup');
        expect(wrapper.text()).toContain('Side Cup');
        expect(wrapper.text()).toContain('50 € Gutschein');
        expect(wrapper.text()).toContain('Headset');
        expect(wrapper.findAll('.logo')).toHaveLength(1);
    });

    it('lets a long placement wrap instead of widening the card', () => {
        const wrapper = mount(PrizesCard, {
            props: { competitions } as never,
            global,
        });
        const pill = wrapper
            .findAll('li li span')
            .find((span) => span.text().startsWith('Platz-2-bis-4'));

        expect(pill?.classes()).toEqual(
            expect.arrayContaining(['max-w-full', 'min-w-0', 'break-words']),
        );
    });
});
