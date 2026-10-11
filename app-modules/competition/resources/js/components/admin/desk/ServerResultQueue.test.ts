// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import ServerResultQueue from './ServerResultQueue.vue';

/**
 * Spec A8 / #429: the desk's game-server result queue. A row reads without
 * the on-screen stage's matches (its stage, sides and the winner the server
 * named travel with it), a row's buttons are off while its request is in
 * flight, and reject asks first and posts only after a yes.
 */
const posted = vi.hoisted(() => ({
    calls: [] as {
        url: string;
        data: unknown;
        options: Record<string, () => void>;
    }[],
}));
const answer = vi.hoisted(() => ({ value: true }));
const asked = vi.hoisted(() => ({ dialogs: [] as unknown[] }));

vi.mock('laravel-vue-i18n', () => ({
    trans: (key: string, replacements?: Record<string, string>) =>
        Object.entries(replacements ?? {}).reduce(
            (text, [name, value]) => text.replace(`:${name}`, value),
            key,
        ),
}));

vi.mock('@/lib/datetime', () => ({
    formatDateTime: (value: string) => value,
}));

vi.mock('@inertiajs/vue3', () => ({
    router: {
        post: (
            url: string,
            data: unknown,
            options: Record<string, () => void>,
        ) => {
            posted.calls.push({ url, data, options });
        },
    },
}));

vi.mock('@/composables/useConfirm', () => ({
    useConfirm: () => async (dialog: unknown) => {
        asked.dialogs.push(dialog);

        return answer.value;
    },
}));

vi.mock('@/routes/admin/competition-matches/server-result', () => ({
    confirm: (id: string) => ({ url: `/m/${id}/confirm` }),
    reject: (id: string) => ({ url: `/m/${id}/reject` }),
}));

const result = {
    matchId: 'm9',
    reportId: 'rep9',
    bracket: null,
    round: 2,
    position: 1,
    scores: { 1: 1, 2: 1 } as unknown as (number | null)[],
    reportedAt: '2026-11-21T19:42:00+00:00',
    escalatedAt: '2026-11-21T19:43:00+00:00',
    stageName: 'Finals',
    sides: ['Alpha', 'Bravo'],
    disputed: false,
    winnerName: 'Bravo',
};

function queue(overrides: Record<string, unknown> = {}) {
    return mount(ServerResultQueue, {
        props: {
            results: [{ ...result, ...overrides }],
            matches: [],
            canRecord: true,
        },
        global: {
            mocks: {
                $t: (key: string, r?: Record<string, string>) =>
                    Object.entries(r ?? {}).reduce(
                        (text, [n, v]) => text.replace(`:${n}`, v),
                        key,
                    ),
            },
        },
    });
}

beforeEach(() => {
    posted.calls = [];
    asked.dialogs = [];
    answer.value = true;
});

describe('ServerResultQueue', () => {
    it('names the stage, the sides and the winner the server named without the stage on screen', () => {
        const text = queue().text();

        expect(text).toContain('Finals · Round 2 · Match 1');
        expect(text).toContain('Alpha 1 : Bravo 1');
        expect(text).toContain('Winner named by the server: Bravo');
    });

    it('turns a row off while its request is in flight', async () => {
        const wrapper = queue();
        const confirm = wrapper.findAll('button')[0];

        await confirm.trigger('click');
        expect(posted.calls).toHaveLength(1);
        expect(posted.calls[0].url).toBe('/m/m9/confirm');
        expect(posted.calls[0].data).toEqual({ reportId: 'rep9' });

        posted.calls[0].options.onStart();
        await wrapper.vm.$nextTick();
        expect(
            wrapper
                .findAll('button')
                .every((b) => b.attributes('disabled') !== undefined),
        ).toBe(true);

        posted.calls[0].options.onFinish();
        await wrapper.vm.$nextTick();
        expect(
            wrapper
                .findAll('button')
                .some((b) => b.attributes('disabled') !== undefined),
        ).toBe(false);
    });

    it('asks before rejecting and posts only after a yes', async () => {
        const wrapper = queue();
        const reject = wrapper.findAll('button')[1];

        answer.value = false;
        await reject.trigger('click');
        await vi.waitFor(() => expect(asked.dialogs).toHaveLength(1));
        expect(posted.calls).toHaveLength(0);

        answer.value = true;
        await reject.trigger('click');
        await vi.waitFor(() => expect(posted.calls).toHaveLength(1));
        expect(posted.calls[0].url).toBe('/m/m9/reject');
        expect(asked.dialogs[1]).toMatchObject({ destructive: true });
    });

    it('offers no confirm on a disputed match', () => {
        const buttons = queue({ disputed: true }).findAll('button');

        expect(buttons).toHaveLength(1);
        expect(buttons[0].text()).toBe('Reject');
    });
});
