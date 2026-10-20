// @vitest-environment jsdom
import { flushPromises, mount } from '@vue/test-utils';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { formatCalendarDate } from '@/lib/datetime';
import SubjectRequestsCard from './SubjectRequestsCard.vue';

vi.mock('@inertiajs/vue3', () => ({
    Link: { props: ['href'], template: '<a :href="href"><slot /></a>' },
    usePage: () => ({
        props: { admin: { selection: { brandId: null, running: [] } } },
    }),
}));

const fetchMock = vi.fn();

function mountCard() {
    return mount(SubjectRequestsCard, {
        props: {
            endpoint: '/admin/dashboard/compliance/subject-requests',
            period: '',
        },
        global: {
            mocks: {
                $t: (key: string, replace?: Record<string, string>) =>
                    Object.entries(replace ?? {}).reduce(
                        (text, [name, value]) =>
                            text.replace(`:${name}`, value),
                        key,
                    ),
            },
        },
    });
}

describe('SubjectRequestsCard', () => {
    beforeEach(() => {
        fetchMock.mockReset();
        vi.stubGlobal('fetch', fetchMock);
    });

    afterEach(() => {
        vi.unstubAllGlobals();
    });

    it('shows the open count, the overdue count and the nearest deadline', async () => {
        fetchMock.mockResolvedValue({
            ok: true,
            json: async () => ({
                open: 2,
                overdue: 1,
                nearestDeadline: '2026-10-30',
                url: '/admin/subject-requests',
            }),
        });
        const wrapper = mountCard();
        await flushPromises();

        expect(wrapper.find('[data-test="subject-requests-open"]').text()).toBe(
            '2',
        );
        expect(
            wrapper.find('[data-test="subject-requests-overdue"]').text(),
        ).toContain('1');
        const nearest = wrapper.find('[data-test="subject-requests-nearest"]');
        const date = formatCalendarDate('2026-10-30', { dateStyle: 'medium' });

        expect(date).toContain('30');
        expect(nearest.text()).toBe(`Next deadline: ${date}`);
        expect(wrapper.find('a').attributes('href')).toBe(
            '/admin/subject-requests',
        );
    });

    it('hides the overdue and deadline lines for an empty queue', async () => {
        fetchMock.mockResolvedValue({
            ok: true,
            json: async () => ({
                open: 0,
                overdue: 0,
                nearestDeadline: null,
                url: '/admin/subject-requests',
            }),
        });
        const wrapper = mountCard();
        await flushPromises();

        expect(
            wrapper.find('[data-test="subject-requests-overdue"]').exists(),
        ).toBe(false);
        expect(
            wrapper.find('[data-test="subject-requests-nearest"]').exists(),
        ).toBe(false);
    });
});
