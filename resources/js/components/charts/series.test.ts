import { describe, expect, it } from 'vitest';
import { colourAt, foldSeries, seriesLabels } from './series';
import type { ChartSeries } from './series';

const series = (label: string, values: number[]): ChartSeries => ({
    label,
    colorIndex: 1,
    points: values.map((value, index) => ({ label: `d${index + 1}`, value })),
});

describe('foldSeries', () => {
    it('leaves five series or fewer exactly as the caller coloured them', () => {
        const five = ['A', 'B', 'C', 'D', 'E'].map((label, index) => ({
            ...series(label, [index]),
            colorIndex: colourAt(index),
        }));

        expect(foldSeries(five, 'Others')).toBe(five);
    });

    it('keeps the four largest in their order and adds the rest up as one series in colour 5', () => {
        const folded = foldSeries(
            [
                series('A', [1, 1]),
                series('B', [5, 5]),
                series('C', [2, 0]),
                series('D', [9, 0]),
                series('E', [0, 3]),
                series('F', [4, 4]),
                series('G', [0, 1]),
            ],
            'Others',
        );

        expect(folded.map((s) => s.label)).toEqual([
            'B',
            'D',
            'E',
            'F',
            'Others',
        ]);
        expect(folded.map((s) => s.colorIndex)).toEqual([1, 2, 3, 4, 5]);
        expect(folded[4].points).toEqual([
            { label: 'd1', value: 3 },
            { label: 'd2', value: 2 },
        ]);
    });
});

describe('seriesLabels', () => {
    it('reads the x labels off the longest series', () => {
        expect(seriesLabels([series('A', [1]), series('B', [1, 2])])).toEqual([
            'd1',
            'd2',
        ]);
        expect(seriesLabels([])).toEqual([]);
    });
});
