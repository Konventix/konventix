/**
 * Arrow-key movement between the places of a plan (D-RES-16, ADR-0093): the
 * public seat plan makes its places reachable by keyboard with a roving tab
 * stop — one place is in the tab order, the arrow keys move to its neighbour —
 * instead of putting up to ~2000 seats into it. Pure so the choice is testable.
 */
import type { Orientation, Point } from './transform';
import { IDENTITY_ORIENTATION, rotateVector } from './transform';

export type Direction = 'left' | 'right' | 'up' | 'down';

const AXES: Record<Direction, Point> = {
    left: { x: -1, y: 0 },
    right: { x: 1, y: 0 },
    up: { x: 0, y: -1 },
    down: { x: 0, y: 1 },
};

/**
 * The place next to `from` in a direction **as the viewer sees it**: the plan
 * may be turned (`orientation`), so a plan-space offset is carried through the
 * turn before it is compared with the arrow. Among the places that lie ahead,
 * the nearest wins, with a sideways offset counting double so "down" prefers
 * the seat straight below to a nearer one that is off to the side. `null` when
 * nothing lies in that direction — the focus stays where it is.
 */
export function nearestPlaceInDirection<
    T extends { id: string; center: Point },
>(
    places: readonly T[],
    from: T,
    direction: Direction,
    orientation: Orientation = IDENTITY_ORIENTATION,
): T | null {
    const axis = AXES[direction];
    let best: T | null = null;
    let bestScore = Number.POSITIVE_INFINITY;

    for (const place of places) {
        if (place.id === from.id) {
            continue;
        }

        const offset = rotateVector(
            {
                x: place.center.x - from.center.x,
                y: place.center.y - from.center.y,
            },
            orientation,
        );
        const ahead = offset.x * axis.x + offset.y * axis.y;
        const aside = Math.abs(offset.x * axis.y - offset.y * axis.x);

        if (ahead <= 0) {
            continue;
        }

        const score = ahead + 2 * aside;

        if (score < bestScore) {
            best = place;
            bestScore = score;
        }
    }

    return best;
}

/** The arrow key a keyboard event names, or `null`. */
export function directionOfKey(key: string): Direction | null {
    switch (key) {
        case 'ArrowLeft':
            return 'left';
        case 'ArrowRight':
            return 'right';
        case 'ArrowUp':
            return 'up';
        case 'ArrowDown':
            return 'down';
        default:
            return null;
    }
}
