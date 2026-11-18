// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import SwissRoundPanel from './SwissRoundPanel.vue';

/**
 * #792: the Swiss stage's "Pair the next round". The button is off, with the
 * reason beside it, while a match of the round is open and after the last
 * round; it asks first and posts only after a yes.
 */
const posted = vi.hoisted(() => ({ urls: [] as string[] }));
const answer = vi.hoisted(() => ({ value: true }));

vi.mock('laravel-vue-i18n', () => ({
    trans: (key: string, replacements?: Record<string, string | number>) =>
        Object.entries(replacements ?? {}).reduce(
            (text, [name, value]) => text.replace(`:${name}`, String(value)),
            key,
        ),
}));

vi.mock('@inertiajs/vue3', () => ({
    router: {
        post: (url: string) => {
            posted.urls.push(url);
        },
    },
}));

vi.mock('@/composables/useConfirm', () => ({
    useConfirm: () => async () => answer.value,
}));

vi.mock('@/routes/admin/competition-stages', () => ({
    pairNextRound: (id: string) => ({ url: `/s/${id}/pair-next-round` }),
}));

function panel(
    swiss: Partial<Konventix.Competition.Data.DeskSwissData>,
    canManage = true,
) {
    return mount(SwissRoundPanel, {
        props: {
            stageId: 's1',
            canManage,
            swiss: {
                round: 1,
                totalRounds: 3,
                canPair: true,
                reason: null,
                openMatches: 0,
                lateEntryUntil: null,
                lateEntryOpen: false,
                lateEntryNextRound: null,
                lateEntryReason: null,
                ...swiss,
            },
        },
        global: {
            mocks: {
                $t: (key: string, r?: Record<string, string | number>) =>
                    Object.entries(r ?? {}).reduce(
                        (text, [n, v]) => text.replace(`:${n}`, String(v)),
                        key,
                    ),
            },
        },
    });
}

beforeEach(() => {
    posted.urls = [];
    answer.value = true;
});

describe('SwissRoundPanel', () => {
    it('names the round and pairs the next one after a yes', async () => {
        const wrapper = panel({});

        expect(wrapper.text()).toContain('Round 1 of 3');

        await wrapper.find('button').trigger('click');
        await vi.waitFor(() =>
            expect(posted.urls).toEqual(['/s/s1/pair-next-round']),
        );
    });

    it('posts nothing when the desk says no', async () => {
        answer.value = false;
        const wrapper = panel({});

        await wrapper.find('button').trigger('click');
        await vi.waitFor(() => expect(posted.urls).toEqual([]));
    });

    it('is off while the round is open, and says why', () => {
        const wrapper = panel({
            canPair: false,
            reason: 'round_open',
            openMatches: 2,
        });

        expect(wrapper.find('button').attributes('disabled')).toBeDefined();
        expect(wrapper.text()).toContain('Round 1 is not finished: 2 open.');
    });

    it('is off after the last round, and says why', () => {
        const wrapper = panel({
            round: 3,
            canPair: false,
            reason: 'last_round_played',
        });

        expect(wrapper.find('button').attributes('disabled')).toBeDefined();
        expect(wrapper.text()).toContain('All 3 rounds are played.');
    });

    it('says nothing about late entry without a reason', () => {
        expect(panel({}).text()).not.toContain('Late entry');
    });

    it("says why late entry is closed, in the server's words (#797)", () => {
        expect(
            panel({
                lateEntryReason:
                    'Late entry is not switched on for this stage. Set "Late entry until round" on the stage first.',
            }).text(),
        ).toContain('Late entry is not switched on for this stage.');
    });

    it('says where a late entry would join while it is open, and when it ended (#793)', () => {
        expect(
            panel({
                lateEntryUntil: 2,
                lateEntryOpen: true,
                lateEntryNextRound: 2,
            }).text(),
        ).toContain(
            'Late entry is open until round 2: somebody added now plays from round 2.',
        );

        expect(
            panel({
                round: 2,
                lateEntryUntil: 2,
                lateEntryOpen: false,
                lateEntryNextRound: 3,
                lateEntryReason:
                    'Late entry ended with round 2; round 3 is the next to pair.',
            }).text(),
        ).toContain(
            'Late entry ended with round 2; round 3 is the next to pair.',
        );
    });

    it('offers no button without the schedule power', () => {
        expect(panel({}, false).find('button').exists()).toBe(false);
    });
});
