/**
 * The series shape every multi-series chart of the console shares
 * (dashboards, #503): one label, one theme colour (`--chart-1..5`), and
 * ordered points. Points of different series line up by position; the x
 * labels are the longest series' labels.
 *
 * The theme has five chart colours and no more, so a chart never invents a
 * sixth: `foldSeries()` keeps the four largest series (by total) in their
 * original order and adds the rest up into one "Others" series in colour 5.
 * Five or fewer series keep the caller's colours untouched — colour follows
 * the entity, not its rank.
 */
export type ChartColorIndex = 1 | 2 | 3 | 4 | 5;

export type ChartPoint = { label: string; value: number };

export type ChartSeries = {
    label: string;
    colorIndex: ChartColorIndex;
    points: ChartPoint[];
};

export const CHART_COLOURS = 5;

/**
 * Legend dots per colour, spelled out so Tailwind's scanner generates them
 * (a class built from a template string would never be found).
 */
export const chartDotClass: Record<ChartColorIndex, string> = {
    1: 'bg-chart-1',
    2: 'bg-chart-2',
    3: 'bg-chart-3',
    4: 'bg-chart-4',
    5: 'bg-chart-5',
};

/** The paint of a series as an SVG presentation attribute (no inline style). */
export function chartColour(index: ChartColorIndex): string {
    return `var(--chart-${index})`;
}

/** The colour of the series at `position` (0-based) when the caller has none in mind. */
export function colourAt(position: number): ChartColorIndex {
    return ((position % CHART_COLOURS) + 1) as ChartColorIndex;
}

function total(series: ChartSeries): number {
    return series.points.reduce((sum, point) => sum + point.value, 0);
}

export function seriesLabels(series: ChartSeries[]): string[] {
    let longest: ChartSeries | null = null;

    for (const entry of series) {
        if (longest === null || entry.points.length > longest.points.length) {
            longest = entry;
        }
    }

    return longest === null ? [] : longest.points.map((point) => point.label);
}

export function foldSeries(
    series: ChartSeries[],
    othersLabel: string,
): ChartSeries[] {
    if (series.length <= CHART_COLOURS) {
        return series;
    }

    const ranked = series
        .map((entry, index) => ({ entry, index, total: total(entry) }))
        .sort((a, b) => b.total - a.total || a.index - b.index);

    const kept = ranked
        .slice(0, CHART_COLOURS - 1)
        .sort((a, b) => a.index - b.index)
        .map(({ entry }, position) => ({
            ...entry,
            colorIndex: colourAt(position),
        }));

    const rest = ranked.slice(CHART_COLOURS - 1).map(({ entry }) => entry);

    const others: ChartSeries = {
        label: othersLabel,
        colorIndex: 5,
        points: seriesLabels(rest).map((label, index) => ({
            label,
            value: rest.reduce(
                (sum, entry) => sum + (entry.points[index]?.value ?? 0),
                0,
            ),
        })),
    };

    return [...kept, others];
}
