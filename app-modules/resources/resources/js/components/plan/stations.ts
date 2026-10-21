import type { Point } from './transform';

/**
 * Stations on the plan (ADR-0086, D-RES-01): the pure geometry behind
 * `PlanStation.vue` and the editor's station tool. No Vue, no DOM, so the
 * heading maths can be unit-tested and the point of view (F3) can build on it.
 *
 * A station's **heading** is its element `rotation`, plus the rotation of
 * every ancestor, in degrees clockwise from the top edge of the plan as drawn
 * (towards smaller y): 0 looks up, 90 looks right (towards larger x), 180
 * looks down, 270 looks left. That is SVG's `rotate()` in this Y-down plan,
 * applied to an arrow that points up, and it is exactly what the backend
 * projects into `resource_stations.heading_degrees`
 * (`Plans\StationProjector::heading()`); the two must stay in step.
 */
type Element = Konventix.Resources.Data.PlanElementData;
type StationType = Konventix.Resources.Enums.StationType;

export const STATION_TYPES: readonly StationType[] = [
    'checkin',
    'infopoint',
    'tournament_desk',
    'coffee_bar',
    'pickup',
];

/** Radius of a station's disc, and of the point shape the editor gives it. */
export const STATION_RADIUS_MM = 400;

/** Deeper than any sane plan; guards the parent-chain walk against a cyclic parent. */
const MAX_DEPTH = 32;

/** Tokens only (`konventix/no-palette-colors`): the disc, its ring and the arrow. */
export const STATION_FILL = {
    disc: 'var(--surface-raised)',
    ring: 'var(--accent)',
    arrow: 'var(--accent)',
    text: 'var(--text)',
    inactive: 'var(--text-muted)',
} as const;

/**
 * Degrees clockwise from the plan's top edge, in `[0, 360)`, two decimals —
 * the same normalisation as the backend, so `359.999` is `0`, not `360`.
 */
export function normalizeHeading(degrees: number): number {
    const wrapped = (((Math.round(degrees * 100) / 100) % 360) + 360) % 360;

    return Math.round(wrapped * 100) / 100 + 0;
}

/**
 * The element's own rotation plus every ancestor's, unwrapped. A cyclic
 * parent chain is walked at most `MAX_DEPTH` times and then treated as having
 * no further parent, rather than hanging.
 */
export function absoluteRotation(
    element: Element,
    index: Map<string, Element>,
): number {
    let total = element.rotation;
    const seen = new Set([element.id]);
    let current = element;
    let depth = 0;

    while (current.parentId !== null && depth < MAX_DEPTH) {
        const parent = index.get(current.parentId);

        if (!parent || seen.has(parent.id)) {
            break;
        }

        total += parent.rotation;
        seen.add(parent.id);
        current = parent;
        depth += 1;
    }

    return total;
}

/** The world heading of a station, `[0, 360)`. */
export function stationHeading(
    element: Element,
    index: Map<string, Element>,
): number {
    return normalizeHeading(absoluteRotation(element, index));
}

/**
 * The unit vector a heading points along in plan coordinates (Y down):
 * heading 0 is `(0, -1)`, 90 is `(1, 0)`. Components are rounded to six
 * decimals so a right angle gives exact zeros.
 */
export function headingVector(heading: number): Point {
    const radians = (heading * Math.PI) / 180;
    const round = (value: number): number => Math.round(value * 1e6) / 1e6 + 0;

    return { x: round(Math.sin(radians)), y: round(-Math.cos(radians)) };
}

export type HeadingDirection =
    | 'up'
    | 'up-right'
    | 'right'
    | 'down-right'
    | 'down'
    | 'down-left'
    | 'left'
    | 'up-left';

const DIRECTIONS: readonly HeadingDirection[] = [
    'up',
    'up-right',
    'right',
    'down-right',
    'down',
    'down-left',
    'left',
    'up-left',
];

/** The eighth of the compass a heading falls in, centred on the axes and diagonals. */
export function headingDirection(heading: number): HeadingDirection {
    const sector = Math.round(normalizeHeading(heading) / 45) % 8;

    return DIRECTIONS[sector];
}

/**
 * The arrow that shows the heading, in the station's own frame with the
 * origin at the disc's centre and "up" (`-y`) as 0°: a triangle whose base
 * sits just outside the disc. The caller rotates it by the heading.
 */
export function arrowPath(radius: number = STATION_RADIUS_MM): string {
    const base = radius + radius * 0.15;
    const tip = radius + radius * 0.9;
    const half = radius * 0.45;

    return `M 0 ${-tip} L ${half} ${-base} L ${-half} ${-base} Z`;
}

/**
 * The own `rotation` that gives `element` the wanted world heading: the
 * wanted heading minus what its ancestors already turn, wrapped. This is how
 * the inspector's "up / right / down / left" buttons work for a station
 * inside a rotated zone.
 */
export function rotationForHeading(
    element: Element,
    index: Map<string, Element>,
    heading: number,
): number {
    const inherited = absoluteRotation(element, index) - element.rotation;

    return normalizeHeading(heading - inherited);
}

/**
 * Which side of the disc the name goes on, *on screen*: opposite the arrow,
 * so the arrow never points into its own label. `quarterTurns` is the
 * view's turn (D-RES-02): the arrow turns with the plan, the label does not,
 * so the arrow's screen heading is the world heading plus the turn. The
 * arrow counts as pointing down when its screen direction is more than
 * halfway towards the bottom edge (heading 120° to 240°).
 */
export function labelSide(
    heading: number,
    quarterTurns: number = 0,
): 'above' | 'below' {
    const onScreen = normalizeHeading(heading + quarterTurns * 90);
    const down = -Math.cos((onScreen * Math.PI) / 180);

    return down > 0.5 ? 'above' : 'below';
}
