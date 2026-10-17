// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { afterEach, describe, expect, it } from 'vitest';
import { configureDateTime } from '@/lib/datetime';
import SupportEscalationCard from './SupportEscalationCard.vue';

const text = (key: string, values: Record<string, string> = {}) =>
    Object.entries(values).reduce(
        (out, [name, value]) => out.replace(`:${name}`, value),
        key,
    );

const mountCard = (
    props: Partial<InstanceType<typeof SupportEscalationCard>['$props']>,
) =>
    mount(SupportEscalationCard, {
        props: {
            escalations: [],
            nextEscalationAt: null,
            escalationTimezone: 'Europe/Berlin',
            ...props,
        },
        global: { mocks: { $t: text } },
    });

describe('SupportEscalationCard', () => {
    afterEach(() => configureDateTime({ timezone: 'UTC' }));

    it('shows the next stage in the brand zone, not the viewer zone', () => {
        configureDateTime({ timezone: 'America/New_York' });

        const wrapper = mountCard({
            nextEscalationAt: '2026-11-20T13:30:00Z',
            escalationTimezone: 'Europe/Berlin',
        });

        expect(wrapper.text()).toContain('14:30');
        expect(wrapper.text()).not.toContain('08:30');
        expect(wrapper.text()).toMatch(/MEZ|CET|GMT\+1/);
    });

    it('shows when a pending stage one is due before any stage fired', () => {
        const wrapper = mountCard({
            escalations: [],
            nextEscalationAt: '2026-11-20T13:30:00Z',
            escalationTimezone: 'Europe/Berlin',
        });

        expect(wrapper.text()).toContain('Next stage at');
        expect(wrapper.text()).toContain('14:30');
    });

    it('names deleted people "Deleted account"', () => {
        const wrapper = mountCard({
            escalations: [
                {
                    stagePosition: 1,
                    escalatedAt: '2026-11-20T10:00:00Z',
                    notified: [{ id: 'u1', name: null }],
                    skipped: [{ id: 'u2', name: null }],
                },
            ],
        });

        const items = wrapper.findAll('li').map((li) => li.text());

        expect(items).toEqual(['Deleted account', 'Deleted account']);
        expect(wrapper.text()).not.toContain('u1');
        expect(wrapper.text()).not.toContain('u2');
    });
});
