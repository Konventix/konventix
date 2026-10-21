// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import FieldList from './FieldList.vue';

/**
 * The competition page's field (design §10): teams with their rosters and the
 * "looking for a team" list print handles, never real names (ADR-0065).
 */
vi.mock('@inertiajs/vue3', () => ({
    Link: {
        props: ['href'],
        template: '<a :href="href"><slot /></a>',
    },
}));

vi.mock('@/routes/competition/team', () => ({
    page: () => ({ url: '/team' }),
}));

const global = {
    mocks: {
        $t: (key: string) => key,
        $tChoice: (key: string) => key,
    },
};

describe('FieldList', () => {
    it('lists roster members and interested people as handles', () => {
        const wrapper = mount(FieldList, {
            props: {
                eventSlug: 'e',
                competitionSlug: 'cup',
                teams: [
                    {
                        teamId: 't1',
                        name: 'Kellerkinder',
                        state: 'registered',
                        members: [
                            { username: 'anna', profileUrl: '/u/anna' },
                            { username: 'bea', profileUrl: null },
                            { username: null, profileUrl: null },
                        ],
                    },
                ] as never,
                interested: [
                    { username: 'bernd', profileUrl: null, note: 'Support' },
                ] as never,
            },
            global,
        });

        const text = wrapper.text();

        expect(text).toContain('@anna');
        expect(text).toContain('@bea');
        expect(text).toContain('Player');
        expect(text).toContain('@bernd');
        expect(text).toContain('Support');
        expect(wrapper.find('a[href="/u/anna"]').exists()).toBe(true);
        expect(wrapper.find('a[href="/u/bea"]').exists()).toBe(false);
    });
});
