// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import CompetitionFormatSections from './CompetitionFormatSections.vue';

/**
 * #799: a competition with one stage shows no hint of a next stage, so the
 * Grand Prix table drops its "Advances" marks; two or more stages keep them.
 */
vi.mock('@inertiajs/vue3', () => ({ router: { post: vi.fn() } }));
vi.mock('@/routes/admin/competition-stages', () => ({
    decideTie: () => ({ url: '/x' }),
}));

const stubs = {
    BracketView: true,
    GrandPrixRaces: true,
    ScheduleList: true,
    ScoreEntryForm: true,
};

function stage(id: string, sequence: number) {
    return {
        id,
        name: `Stage ${sequence}`,
        format: 'grand_prix',
        sequence,
        current: sequence === 1,
        started: true,
    };
}

function render(stages: unknown[]) {
    const page = {
        event: { slug: 'e', name: 'Event', timezone: 'UTC' },
        competition: {
            slug: 'gp',
            format: 'grand_prix',
            unit: null,
            decimals: null,
            grandPrix: { lobbyMode: 'reshuffle' },
        },
        viewer: { canSubmitScore: false, entrantId: null },
        bracket: null,
        standings: [
            {
                entrantId: 'a',
                teamName: 'Ada',
                group: null,
                placement: 1,
                wins: 2,
                losses: 0,
                draws: 0,
                points: 20,
                tiebreaker: null,
                advance: 'advances',
                score: null,
                joinedRound: null,
            },
        ],
        stages,
    };

    return mount(CompetitionFormatSections, {
        props: { page: page as never, shownIsCurrent: true },
        global: {
            stubs,
            mocks: { $t: (key: string) => key, $tChoice: (key: string) => key },
        },
    });
}

describe('Grand Prix standings on the public page', () => {
    it('prints no advance marks and no advancing column for one stage', () => {
        const wrapper = render([stage('s1', 1)]);

        expect(wrapper.text()).toContain('Ada');
        expect(wrapper.text()).not.toContain('Advances');
        expect(wrapper.find('[data-advance]').exists()).toBe(true);
        expect(wrapper.findAll('thead th')).toHaveLength(4);
        expect(wrapper.findAll('tbody tr:first-child td')).toHaveLength(4);
    });

    it('keeps the marks and the column with two stages', () => {
        const wrapper = render([stage('s1', 1), stage('s2', 2)]);

        expect(wrapper.text()).toContain('Advances');
        expect(wrapper.findAll('thead th')).toHaveLength(5);
        expect(wrapper.findAll('tbody tr:first-child td')).toHaveLength(5);
    });
});
