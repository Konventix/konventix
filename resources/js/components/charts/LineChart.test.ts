// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { beforeAll, describe, expect, it } from 'vitest';
import LineChart from './LineChart.vue';

beforeAll(() => {
    globalThis.ResizeObserver = class {
        observe(): void {}
        unobserve(): void {}
        disconnect(): void {}
    } as unknown as typeof ResizeObserver;
});

const base = {
    title: 'Sales',
    valueLabel: 'Tickets',
    labelHeader: 'Date',
    emptyText: 'Nothing sold yet.',
    tableLabel: 'Show as table',
};

describe('LineChart', () => {
    it('draws a line path and a table for a series', () => {
        const wrapper = mount(LineChart, {
            props: {
                ...base,
                points: [
                    { label: '10 Mar', value: 1 },
                    { label: '11 Mar', value: 4 },
                    { label: '12 Mar', value: 4 },
                ],
            },
        });

        const line = wrapper.find('path[stroke="var(--chart-1)"]');
        expect(line.exists()).toBe(true);
        expect(line.attributes('d')).toMatch(/^M.* L.* L/);
        expect(wrapper.find('svg').attributes('role')).toBe('img');
        expect(wrapper.find('svg').attributes('aria-label')).toContain('4');
        expect(wrapper.findAll('tbody tr')).toHaveLength(3);
        expect(wrapper.text()).not.toContain('Nothing sold yet.');
    });

    it('shows the empty text and no plot for an empty series', () => {
        const wrapper = mount(LineChart, { props: { ...base, points: [] } });

        expect(wrapper.text()).toContain('Nothing sold yet.');
        expect(wrapper.find('svg').exists()).toBe(false);
    });

    it('renders a single point without a broken path', () => {
        const wrapper = mount(LineChart, {
            props: { ...base, points: [{ label: '10 Mar', value: 2 }] },
        });

        expect(
            wrapper.find('path[stroke="var(--chart-1)"]').attributes('d'),
        ).not.toContain('NaN');
    });
});
