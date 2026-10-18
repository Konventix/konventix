/**
 * The dashboard period as a query string (#503): what the page puts in its
 * URL and what every card appends to its endpoint, so a card reads exactly
 * the period the page shows.
 */
export type DashboardPeriodQuery = {
    period: string;
    from?: string;
    to?: string;
};

export function periodQuery(
    period: Konventix.Platform.Data.DashboardPeriodData,
): DashboardPeriodQuery {
    return period.preset === 'custom'
        ? { period: 'custom', from: period.from, to: period.to }
        : { period: period.preset };
}

export function periodQueryString(query: DashboardPeriodQuery): string {
    const params = new URLSearchParams({ period: query.period });

    if (query.from !== undefined) {
        params.set('from', query.from);
    }

    if (query.to !== undefined) {
        params.set('to', query.to);
    }

    return params.toString();
}
