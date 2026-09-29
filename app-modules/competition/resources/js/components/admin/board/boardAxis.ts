import { toInstant, toLocalDateTimeInput } from '@/lib/datetime';

/**
 * The board's time axis (board design §7.2): epoch milliseconds in, pixels
 * out. Day boundaries are local midnights on the event's wall clock
 * (ADR-0027), found through the shared datetime helpers — no page builds its
 * own formatter (DateTimeRenderingTest).
 */
export type AxisRange = { start: number; end: number };
export type Zoom = 'event' | 'day' | 'six-hours';
export type DayBoundary = { at: number; date: string };

const HOUR = 3_600_000;

export const ZOOM_SPAN: Record<Exclude<Zoom, 'event'>, number> = {
    day: 24 * HOUR,
    'six-hours': 6 * HOUR,
};

const ZOOMS: Zoom[] = ['event', 'day', 'six-hours'];

export function rangeOf(startsAt: string, endsAt: string): AxisRange {
    return { start: Date.parse(startsAt), end: Date.parse(endsAt) };
}

export function canvasWidth(
    event: AxisRange,
    zoom: Zoom,
    viewport: number,
): number {
    if (zoom === 'event') {
        return viewport;
    }

    return Math.max(
        viewport,
        Math.round(viewport * ((event.end - event.start) / ZOOM_SPAN[zoom])),
    );
}

export function xFor(time: number, event: AxisRange, width: number): number {
    const span = event.end - event.start;

    return span <= 0 ? 0 : ((time - event.start) / span) * width;
}

export function timeFor(x: number, event: AxisRange, width: number): number {
    return width <= 0
        ? event.start
        : event.start + (x / width) * (event.end - event.start);
}

export function bandGeometry(
    startsAt: string,
    endsAt: string,
    event: AxisRange,
    width: number,
): { left: number; width: number } | null {
    const start = Math.max(Date.parse(startsAt), event.start);
    const end = Math.min(Date.parse(endsAt), event.end);

    if (!(end > start)) {
        return null;
    }

    const left = xFor(start, event, width);

    return { left, width: xFor(end, event, width) - left };
}

function nextDate(date: string): string {
    const [year, month, day] = date.split('-').map(Number);

    return new Date(Date.UTC(year, month - 1, day + 1))
        .toISOString()
        .slice(0, 10);
}

export function dayBoundaries(event: AxisRange, zone: string): DayBoundary[] {
    const days: DayBoundary[] = [];
    let date = toLocalDateTimeInput(
        new Date(event.start).toISOString(),
        zone,
    ).slice(0, 10);

    for (let guard = 0; guard < 62 && date !== ''; guard++) {
        const instant = toInstant(`${date}T00:00`, zone);
        const at = instant === null ? Number.NaN : Date.parse(instant);

        if (Number.isNaN(at) || at >= event.end) {
            break;
        }

        if (at > event.start) {
            days.push({ at, date });
        }

        date = nextDate(date);
    }

    return days;
}

export function hashFor(zoom: Zoom, at: number): string {
    return `#zoom=${zoom}&at=${Math.round(at)}`;
}

export function parseHash(hash: string): { zoom: Zoom; at: number | null } {
    const params = new URLSearchParams(hash.replace(/^#/, ''));
    const zoom = params.get('zoom') as Zoom | null;
    const at = Number(params.get('at'));

    return {
        zoom: zoom !== null && ZOOMS.includes(zoom) ? zoom : 'event',
        at: params.has('at') && Number.isFinite(at) ? at : null,
    };
}
