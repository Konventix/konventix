// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { beforeAll, describe, expect, it } from 'vitest';
import BarChart from './BarChart.vue';
import type { ChartColorIndex, ChartSeries } from './series';

beforeAll(() => {
    globalThis.ResizeObserver = class {
        observe(): void {}
        unobserve(): void {}
        disconnect(): void {}
    } as unknown as typeof ResizeObserver;
});

const base = {
    title: 'Mails',
    valueLabel: 'Mails sent',
    labelHeader: 'Date',
    emptyText: 'Nothing sent.',
    tableLabel: 'Show as table',
};

const two: ChartSeries[] = [
    {
        label: 'Brand A',
        colorIndex: 1,
        points: [
            { label: '1 Oct', value: 2 },
            { label: '2 Oct', value: 0 },
            { label: '3 Oct', value: 4 },
        ],
    },
    {
        label: 'Brand B',
        colorIndex: 2,
        points: [
            { label: '1 Oct', value: 1 },
            { label: '2 Oct', value: 3 },
            { label: '3 Oct', value: 1 },
        ],
    },
];

describe('BarChart', () => {
    it('stacks the series per label, skipping zero values, with a legend and a table', () => {
        const wrapper = mount(BarChart, {
            props: { ...base, series: two, mode: 'stacked' },
        });

        const bars = wrapper.findAll('rect[data-test="bar"]');
        expect(bars).toHaveLength(5);
        expect(bars[0].attributes('fill')).toBe('var(--chart-1)');
        expect(bars[0].find('title').text()).toBe('1 Oct – Brand A: 2');
        expect(wrapper.find('svg').attributes('role')).toBe('img');
        expect(wrapper.find('svg').attributes('aria-label')).toBe(
            'Mails: 1 Oct – 3 Oct; Brand A 6, Brand B 5',
        );
        expect(wrapper.findAll('[data-test="legend-item"]')).toHaveLength(2);
        expect(wrapper.findAll('tbody tr')).toHaveLength(3);
        expect(wrapper.findAll('thead th')).toHaveLength(3);
    });

    it('puts the bars of one label side by side when grouped, taller for the larger value', () => {
        const wrapper = mount(BarChart, { props: { ...base, series: two } });

        const bars = wrapper.findAll('rect[data-test="bar"]');
        const first = bars[0];
        const second = bars[1];
        expect(Number(second.attributes('x'))).toBeGreaterThan(
            Number(first.attributes('x')),
        );
        expect(Number(first.attributes('height'))).toBeGreaterThan(
            Number(second.attributes('height')),
        );
    });

    it('folds a sixth series into Others', () => {
        const six = [1, 2, 3, 4, 5, 6].map((n) => ({
            label: `Brand ${n}`,
            colorIndex: 1 as const,
            points: [{ label: '1 Oct', value: n }],
        }));
        const wrapper = mount(BarChart, {
            props: {
                ...base,
                series: six,
                mode: 'stacked',
                othersLabel: 'Weitere',
            },
        });

        const legend = wrapper.findAll('[data-test="legend-item"]');
        expect(legend).toHaveLength(5);
        expect(legend[4].text()).toBe('Weitere');
    });

    it('shows the empty text and no plot without points', () => {
        const wrapper = mount(BarChart, { props: { ...base, series: [] } });

        expect(wrapper.text()).toContain('Nothing sent.');
        expect(wrapper.find('svg').exists()).toBe(false);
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
        const wrapper = mount(BarChart, {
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
