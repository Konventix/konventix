// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';

const inertia = vi.hoisted(() => ({ post: vi.fn() }));

vi.mock('@inertiajs/vue3', () => ({ router: { post: inertia.post } }));
vi.mock('@/routes/messaging/notices', () => ({
    acknowledge: ({ notice }: { notice: string }) => ({
        url: `/notices/${notice}/acknowledge`,
    }),
}));
vi.mock('@/lib/datetime', () => ({
    formatDateTime: (value: string, options?: Intl.DateTimeFormatOptions) =>
        options?.timeZone === undefined
            ? `at ${value}`
            : `at ${value} (${options.timeZone}, ${options.timeZoneName})`,
    withZoneName: { timeZoneName: 'short' },
}));

import NoticeTimelineCard from './NoticeTimelineCard.vue';

type Timeline = Konventix.Messaging.Data.NoticeTimelineData;

const timeline = (overrides: Partial<Timeline> = {}): Timeline => ({
    id: 'n1',
    type: 'commerce.payment-failed',
    typeLabel: 'Payment failed',
    delivery: 'chain',
    raisedAt: '2026-10-14T10:00:00+00:00',
    stages: [
        {
            position: 1,
            reachedAt: '2026-10-14T10:00:00+00:00',
            notified: ['Ada'],
            skipped: ['Bob'],
            onCallGap: false,
        },
    ],
    nextStageAt: null,
    state: {
        id: 'n1',
        acknowledgedAt: null,
        acknowledgedBy: null,
        canAcknowledge: true,
    },
    ...overrides,
});

const mountCard = (timelines: Timeline[], timezone?: string) =>
    mount(NoticeTimelineCard, {
        props: { timelines, timezone },
        global: {
            mocks: {
                $t: (key: string, values: Record<string, string> = {}) =>
                    Object.entries(values).reduce(
                        (text, [name, value]) =>
                            text.replace(`:${name}`, value),
                        key,
                    ),
            },
        },
    });

describe('NoticeTimelineCard', () => {
    it('renders nothing for a subject without notices', () => {
        expect(mountCard([]).html()).toBe('<!--v-if-->');
    });

    it('shows the stages, the skipped people, the next stage and the button', async () => {
        const wrapper = mountCard([
            timeline({ nextStageAt: '2026-10-14T10:30:00+00:00' }),
        ]);

        expect(wrapper.text()).toContain('Stage 1');
        expect(wrapper.text()).toContain('Ada');
        expect(wrapper.text()).toContain('Skipped (no access)');
        expect(wrapper.text()).toContain('Bob');
        expect(wrapper.text()).toContain(
            'Next stage at at 2026-10-14T10:30:00+00:00',
        );

        await wrapper.get('button').trigger('click');

        expect(inertia.post).toHaveBeenCalledWith(
            '/notices/n1/acknowledge',
            {},
            expect.objectContaining({ preserveScroll: true }),
        );
    });

    it('shows the next stage on the clock the night pause counts in, when given', () => {
        const wrapper = mountCard(
            [timeline({ nextStageAt: '2026-10-15T06:00:00+00:00' })],
            'Europe/Berlin',
        );

        expect(wrapper.text()).toContain(
            'Next stage at at 2026-10-15T06:00:00+00:00 (Europe/Berlin, short)',
        );
    });

    it('offers no button for a notice nobody may acknowledge (D-NTF-04 opt-out)', () => {
        const wrapper = mountCard([
            timeline({
                state: {
                    id: 'n1',
                    acknowledgedAt: null,
                    acknowledgedBy: null,
                    canAcknowledge: false,
                },
            }),
        ]);

        expect(wrapper.find('button').exists()).toBe(false);
        expect(wrapper.text()).not.toContain('Acknowledged by');
    });

    it('shows who acknowledged instead of the button', () => {
        const wrapper = mountCard([
            timeline({
                state: {
                    id: 'n1',
                    acknowledgedAt: '2026-10-14T10:05:00+00:00',
                    acknowledgedBy: 'Ada',
                    canAcknowledge: false,
                },
            }),
        ]);

        expect(wrapper.find('button').exists()).toBe(false);
        expect(wrapper.text()).toContain(
            'Acknowledged by Ada at at 2026-10-14T10:05:00+00:00',
        );
    });

    it('says when a stage met an empty on-call roster', () => {
        const wrapper = mountCard([
            timeline({
                stages: [
                    {
                        position: 1,
                        reachedAt: '2026-10-14T10:00:00+00:00',
                        notified: [],
                        skipped: [],
                        onCallGap: true,
                    },
                ],
            }),
        ]);

        expect(wrapper.text()).toContain(
            'Nobody was on call; the next stage followed at once.',
        );
    });
});
