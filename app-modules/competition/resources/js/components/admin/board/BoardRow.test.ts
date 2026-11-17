// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import BoardRow from './BoardRow.vue';

/**
 * #789: the signup window, the start and "Must finish by" read off the row
 * without a click, on the event's clock; an empty deadline says it runs to
 * the end of the event.
 */
vi.mock('laravel-vue-i18n', () => ({
    getActiveLanguage: () => 'en',
    trans: (key: string, params: Record<string, string> = {}) =>
        key.replace(/:(\w+)/g, (_, name) => params[name] ?? name),
}));
vi.mock('@inertiajs/vue3', () => ({
    Link: { props: ['href'], template: '<a><slot /></a>' },
}));
vi.mock('@/routes/admin/competitions', () => ({
    desk: () => ({ url: '/desk' }),
}));
vi.mock('./BoardBlock.vue', () => ({ default: { render: () => null } }));

const row: Record<string, unknown> = {
    competitionId: 'c1',
    name: 'CS2 Open',
    slug: 'cs2-open',
    disciplineName: 'CS2',
    status: 'published',
    signupOpensAt: '2026-11-18T10:00:00+00:00',
    signupClosesAt: '2026-11-20T08:00:00+00:00',
    startsAt: '2026-11-20T17:00:00+00:00',
    mustFinishBy: null,
    deadline: '2026-11-22T17:00:00+00:00',
    plannedEndsAt: null,
    projectedEndsAt: null,
    slackMinutes: null,
    slackState: null,
    stalled: false,
    phases: [],
    blocks: [],
};

function render(overrides: Record<string, unknown> = {}) {
    return mount(BoardRow, {
        props: {
            row: { ...row, ...overrides } as never,
            range: { start: 0, end: 1 } as never,
            width: 100,
            canDrag: false,
            zone: 'Europe/Berlin',
        },
        global: {
            mocks: {
                $t: (key: string) => key,
            },
        },
    });
}

describe('BoardRow times', () => {
    it('shows the signup window, the start and the end of the event', () => {
        const wrapper = render();

        expect(wrapper.get('[data-testid="board-row-signup"]').text()).toMatch(
            /^Signup .+ – .+$/,
        );
        expect(wrapper.get('[data-testid="board-row-start"]').text()).toContain(
            '18:00',
        );
        expect(wrapper.get('[data-testid="board-row-deadline"]').text()).toBe(
            'End of the event',
        );
    });

    it('shows an explicit deadline and one-sided or absent windows', () => {
        const wrapper = render({
            mustFinishBy: '2026-11-21T20:00:00+00:00',
            signupOpensAt: null,
            startsAt: null,
        });

        expect(wrapper.get('[data-testid="board-row-signup"]').text()).toMatch(
            /^Signup until /,
        );
        expect(wrapper.get('[data-testid="board-row-start"]').text()).toBe('—');
        expect(
            wrapper.get('[data-testid="board-row-deadline"]').text(),
        ).toContain('21:00');
        expect(
            render({ signupOpensAt: null, signupClosesAt: null })
                .get('[data-testid="board-row-signup"]')
                .text(),
        ).toBe('Signup has no time window');
    });
});
