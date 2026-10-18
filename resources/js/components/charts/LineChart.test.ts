// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { beforeAll, describe, expect, it } from 'vitest';
import LineChart from './LineChart.vue';
import type { ChartColorIndex } from './series';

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

    it('draws one path per series with a legend, and a table column per series', () => {
        const wrapper = mount(LineChart, {
            props: {
                ...base,
                series: [
                    {
                        label: 'Revenue',
                        colorIndex: 1,
                        points: [
                            { label: '10 Mar', value: 10 },
                            { label: '11 Mar', value: 20 },
                        ],
                    },
                    {
                        label: 'Refunds',
                        colorIndex: 2,
                        points: [
                            { label: '10 Mar', value: 0 },
                            { label: '11 Mar', value: 5 },
                        ],
                    },
                ],
            },
        });

        expect(wrapper.find('path[stroke="var(--chart-1)"]').exists()).toBe(
            true,
        );
        expect(wrapper.find('path[stroke="var(--chart-2)"]').exists()).toBe(
            true,
        );
        expect(wrapper.findAll('[data-test="legend-item"]')).toHaveLength(2);
        expect(wrapper.find('svg').attributes('aria-label')).toBe(
            'Sales: 10 Mar – 11 Mar; Revenue 20, Refunds 5',
        );
        expect(wrapper.findAll('thead th')).toHaveLength(3);
        expect(wrapper.findAll('tbody tr')).toHaveLength(2);
    });

    it('folds a sixth series into Others', () => {
        const wrapper = mount(LineChart, {
            props: {
                ...base,
                othersLabel: 'Weitere',
                series: [1, 2, 3, 4, 5, 6].map((n) => ({
                    label: `Brand ${n}`,
                    colorIndex: 1 as const,
                    points: [{ label: '10 Mar', value: n }],
                })),
            },
        });

        const legend = wrapper.findAll('[data-test="legend-item"]');
        expect(legend).toHaveLength(5);
        expect(legend[4].text()).toBe('Weitere');
    });

    it('keeps the single-series legend-free look when only points are given', () => {
        const wrapper = mount(LineChart, {
            props: { ...base, points: [{ label: '10 Mar', value: 2 }] },
        });

        expect(wrapper.findAll('[data-test="legend-item"]')).toHaveLength(0);
        expect(wrapper.findAll('thead th')).toHaveLength(2);
    });

    it('renders two series that share a label, each in its own row', async () => {
        const points = [
            { label: '1 Oct', value: 2 },
            { label: '2 Oct', value: 3 },
        ];
        const serie = (label: string, colorIndex: ChartColorIndex) => ({
            label,
            colorIndex,
            points,
        });
        const wrapper = mount(LineChart, {
            props: { ...base, series: [serie('A', 1), serie('B', 2)] },
        });

        await wrapper.setProps({
            series: [
                serie('A', 1),
                serie('Same', 3),
                serie('Same', 4),
                serie('B', 2),
            ],
        });

        expect(wrapper.findAll('thead th')).toHaveLength(5);
        expect(wrapper.findAll('tbody tr:first-child td')).toHaveLength(5);
    });
});
