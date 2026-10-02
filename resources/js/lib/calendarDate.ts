import type { CalendarDate, DateValue } from '@internationalized/date';
import { parseDate } from '@internationalized/date';

/**
 * The bridge between the `YYYY-MM-DD` strings the date fields speak and the
 * calendar's own date type. ADR-0027: a calendar date has no zone, so nothing
 * here ever builds an instant.
 */
export function toCalendarValue(value: string): CalendarDate | undefined {
    if (!/^\d{4}-\d{2}-\d{2}$/.test(value)) {
        return undefined;
    }

    try {
        return parseDate(value);
    } catch {
        return undefined;
    }
}

export function fromCalendarValue(date: DateValue | undefined): string {
    return date?.toString() ?? '';
}
