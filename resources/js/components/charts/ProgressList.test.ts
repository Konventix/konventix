// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';
import ProgressList from './ProgressList.vue';

const base = {
    title: 'Shared budget',
    labelHeader: 'Window',
    valueHeader: 'Sent',
    maxHeader: 'Limit',
    emptyText: 'No limits.',
    tableLabel: 'Show as table',
};

describe('ProgressList', () => {
    it('draws each item against its limit, marks a full one, and tables them', () => {
        const wrapper = mount(ProgressList, {
            props: {
                ...base,
                items: [
                    { label: 'This hour', value: 25, max: 100 },
                    { label: 'Today', value: 500, max: 500 },
                    { label: 'Unlimited', value: 7, max: null },
                ],
            },
        });

        const bars = wrapper.findAll('rect[data-test="progress-bar"]');
        expect(bars).toHaveLength(2);
        expect(bars[0].attributes('width')).toBe('25');
        expect(bars[0].classes()).toContain('fill-chart-1');
        expect(bars[1].classes()).toContain('fill-danger');
        expect(wrapper.findAll('[data-test="progress-item"]')).toHaveLength(3);
        expect(wrapper.find('[role="img"]').attributes('aria-label')).toBe(
            'Shared budget: This hour 25 / 100, Today 500 / 500, Unlimited 7',
        );
        expect(wrapper.findAll('tbody tr')).toHaveLength(3);
        expect(wrapper.findAll('tbody tr')[2].text()).toContain('–');
    });

    it('shows the empty text without items', () => {
        const wrapper = mount(ProgressList, { props: { ...base, items: [] } });

        expect(wrapper.text()).toContain('No limits.');
        expect(wrapper.find('[role="img"]').exists()).toBe(false);
    });

    it('renders two items that share a label, each in its own row', async () => {
        const item = (label: string, value: number) => ({
            label,
            value,
            max: 10,
        });
        const wrapper = mount(ProgressList, {
            props: { ...base, items: [item('A', 1), item('B', 2)] },
        });

        await wrapper.setProps({
            items: [
                item('A', 1),
                item('Same', 3),
                item('Same', 4),
                item('B', 2),
            ],
        });

        expect(wrapper.findAll('rect[data-test="progress-bar"]')).toHaveLength(
            4,
        );
        expect(wrapper.findAll('tbody tr')).toHaveLength(4);
    });

    it('draws a limit of zero or less as a full, danger-coloured bar, consistently', () => {
        const wrapper = mount(ProgressList, {
            props: {
                ...base,
                items: [
                    { label: 'Closed', value: 0, max: 0 },
                    { label: 'Negative', value: 2, max: -5 },
                    { label: 'Open', value: 1, max: 4 },
                ],
            },
        });

        const bars = wrapper.findAll('rect[data-test="progress-bar"]');
        expect(bars).toHaveLength(3);
        expect(bars[0].attributes('width')).toBe('100');
        expect(bars[0].classes()).toContain('fill-danger');
        expect(bars[1].attributes('width')).toBe('100');
        expect(bars[1].classes()).toContain('fill-danger');
        expect(bars[2].attributes('width')).toBe('25');
        expect(bars[2].classes()).toContain('fill-chart-1');
    });
});
