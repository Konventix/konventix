// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import SegmentBar from './SegmentBar.vue';

describe('SegmentBar', () => {
    it('sizes segments by share, skips empty ones in the bar and keeps them in the legend', () => {
        const wrapper = mount(SegmentBar, {
            props: {
                title: 'Seats',
                segments: [
                    { label: 'Booked', value: 1, color: 'red' },
                    { label: 'Held', value: 0, color: 'blue' },
                    { label: 'Free', value: 3, color: 'green' },
                ],
            },
        });

        const drawn = wrapper.findAll('[data-test="segment"]');
        expect(drawn).toHaveLength(2);
        expect(drawn[0].attributes('style')).toContain('width: 25%');
        expect(drawn[1].attributes('style')).toContain('width: 75%');
        expect(wrapper.findAll('li')).toHaveLength(3);
        expect(wrapper.find('[role="img"]').attributes('aria-label')).toBe(
            'Seats: Booked 1, Held 0, Free 3',
        );
    });

    it('draws nothing when the whole is zero', () => {
        const wrapper = mount(SegmentBar, {
            props: {
                title: 'Seats',
                segments: [{ label: 'Free', value: 0, color: 'green' }],
            },
        });

        expect(wrapper.findAll('[data-test="segment"]')).toHaveLength(0);
    });

    it('renders two segments that share a label, each in its own bar part and legend row', async () => {
        const warn = vi.spyOn(console, 'warn').mockImplementation(() => {});
        const segment = (label: string, value: number, color: string) => ({
            label,
            value,
            color,
        });
        const wrapper = mount(SegmentBar, {
            props: {
                title: 'Seats',
                segments: [segment('A', 1, 'red'), segment('B', 2, 'blue')],
            },
        });

        await wrapper.setProps({
            segments: [
                segment('B', 2, 'blue'),
                segment('Same', 3, 'green'),
                segment('Same', 4, 'orange'),
                segment('A', 1, 'red'),
            ],
        });

        expect(wrapper.findAll('[data-test="segment"]')).toHaveLength(4);
        expect(wrapper.findAll('li')).toHaveLength(4);
        expect(
            wrapper.findAll('li').map((row) => row.text().replace(/\s+/g, ' ')),
        ).toEqual(['B2', 'Same3', 'Same4', 'A1']);
        expect(warn).not.toHaveBeenCalled();
        warn.mockRestore();
    });
});
