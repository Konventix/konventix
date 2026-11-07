import { trans } from 'laravel-vue-i18n';
import { formatDateTime } from '@/lib/datetime';

/**
 * What the `ticket-stats` block prints for one row (D-REG-25). The numbers
 * arrive null in a block reduced to its status — the server leaves them out
 * of the props — so every function here works from what a row carries and
 * never invents a figure. Looked up per call, never at import time: the
 * catalog loads after the modules.
 */
type Row = Konventix.Registration.Data.TicketStatsRowData;
type Display = Konventix.Registration.Data.TicketStatsResolvedData['display'];

export type StatsTone = 'success' | 'warning' | 'danger' | 'neutral';

/**
 * The share of the bar to fill, 0 to 100, or null where there is no bar to
 * draw: a block reduced to its status, a group without a ceiling (a type that
 * draws on no quota), and a sale that has not started. A ceiling of zero or
 * less admits nothing, so its bar is full.
 */
export function barShare(row: Row): number | null {
    if (
        row.sold === null ||
        row.total === null ||
        row.state === 'before-sale' ||
        row.state === 'in-carts'
    ) {
        return null;
    }

    if (row.total <= 0) {
        return 100;
    }

    return Math.round(Math.min(100, Math.max(0, (row.sold / row.total) * 100)));
}

/**
 * The colour family of a state. Never the only carrier of the state: the text
 * beside it says the same.
 */
export function statusTone(state: Row['state']): StatsTone {
    switch (state) {
        case 'on-sale':
            return 'success';
        case 'few-left':
            return 'warning';
        case 'sold-out':
            return 'danger';
        case 'in-carts':
            return 'warning';
        default:
            return 'neutral';
    }
}

/**
 * The one-line status of a row. With exact numbers the remaining places are
 * counted out ("47 available", "Only 3 left"); reduced to the status, a few
 * words stand for them ("Available", "Only a few left"). A sale that has not
 * started says when it does, in the reader's zone and language.
 */
export function statusText(row: Row, display: Display): string {
    switch (row.state) {
        case 'before-sale':
            return row.salesStart === null
                ? trans('Not on sale')
                : trans('Sale starts on :date', {
                      date: formatDateTime(row.salesStart, {
                          dateStyle: 'long',
                          timeStyle: 'short',
                      }),
                  });
        case 'sold-out':
            return trans('Sold out');
        case 'in-carts':
            return trans('Currently in carts');
        case 'after-sale':
            return trans('Sale ended');
        case 'few-left':
            return display === 'numbers' && row.available !== null
                ? trans('Only :count left', { count: String(row.available) })
                : trans('Only a few left');
        default:
            return display === 'numbers' && row.available !== null
                ? trans(':count available', { count: String(row.available) })
                : trans('Available');
    }
}

/**
 * "12 of 100 sold" beside the bar, "12 sold" where there is no ceiling, and
 * nothing in a block reduced to its status, before the sale starts, or while
 * the last places sit in carts: the sold figure counts those holds, and
 * "100 of 100 sold" would contradict the "Currently in carts" beside it.
 */
export function figuresText(row: Row): string | null {
    if (
        row.sold === null ||
        row.state === 'before-sale' ||
        row.state === 'in-carts'
    ) {
        return null;
    }

    return row.total === null
        ? trans(':sold sold', { sold: String(row.sold) })
        : trans(':sold of :total sold', {
              sold: String(row.sold),
              total: String(row.total),
          });
}
