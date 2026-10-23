import type { Ref } from 'vue';
import { computed, nextTick, ref } from 'vue';
import { directionOfKey, nearestPlaceInDirection } from './placeNavigation';
import type { Orientation, Point } from './transform';

/**
 * The keyboard half of `SeatPlanScene.vue`'s `inspectable` mode (D-RES-16,
 * ADR-0093), split out to keep the scene near the size guideline: a roving tab
 * stop over the places (one of them is in the tab order, never ~2000), the
 * arrow keys, Home and End to move it, Enter and Space to ask the host to open
 * its card, and the ring that shows where the focus is.
 *
 * Framework-aware (it reads the DOM for the place elements and the focus), so
 * it is exercised through the scene's component tests; the choice of
 * neighbour itself is pure and pinned in `placeNavigation.test.ts`.
 *
 * The ring is drawn by the scene as an SVG shape rather than by an `outline`:
 * not every browser paints an outline on an SVG group. It shows only for a
 * focus the keyboard caused (`:focus-visible`), so a tap does not leave one.
 */
type Placed = { element: { id: string }; center: Point };

/** What a card is anchored to and gets the focus back on: a place of the plan, or a row of the list. */
export type InspectAnchor = HTMLElement | SVGElement;

export function usePlaceKeyboard<P extends Placed>(options: {
    svgRef: Ref<SVGSVGElement | null>;
    places: Ref<readonly P[]>;
    orientation: Ref<Orientation>;
    /** Off, every handler does nothing and no place is in the tab order. */
    active: Ref<boolean>;
    onInspect: (placeId: string, anchor: InspectAnchor | null) => void;
}) {
    const { svgRef, places, orientation, active, onInspect } = options;

    /** The `<g>` of one place, for the host to anchor its card to and to give the focus back to. */
    function placeElement(placeId: string): SVGElement | null {
        return (
            svgRef.value?.querySelector<SVGElement>(
                `[data-place-id="${placeId}"]`,
            ) ?? null
        );
    }

    /** The place that was focused last, else the first; a place that left the plan falls back to the first. */
    const stopId = ref<string | null>(null);
    const tabStop = computed(() =>
        places.value.some((item) => item.element.id === stopId.value)
            ? stopId.value
            : (places.value[0]?.element.id ?? null),
    );

    const ringId = ref<string | null>(null);
    const ringItem = computed(() =>
        places.value.find((item) => item.element.id === ringId.value),
    );

    function onPlaceFocus(item: P, event: FocusEvent): void {
        if (!active.value) {
            return;
        }

        stopId.value = item.element.id;

        try {
            ringId.value = (event.target as InspectAnchor).matches(
                ':focus-visible',
            )
                ? item.element.id
                : null;
        } catch {
            // A browser that does not know the selector: ring every focus.
            ringId.value = item.element.id;
        }
    }

    function onPlaceBlur(item: P): void {
        if (ringId.value === item.element.id) {
            ringId.value = null;
        }
    }

    async function focusPlace(item: P): Promise<void> {
        stopId.value = item.element.id;
        await nextTick();
        placeElement(item.element.id)?.focus();
    }

    function neighbour(item: P, key: string): P | null | undefined {
        const direction = directionOfKey(key);

        if (direction !== null) {
            const entry = (place: P) => ({
                id: place.element.id,
                center: place.center,
                item: place,
            });

            return (
                nearestPlaceInDirection(
                    places.value.map(entry),
                    entry(item),
                    direction,
                    orientation.value,
                )?.item ?? null
            );
        }

        if (key === 'Home') {
            return places.value[0] ?? null;
        }

        if (key === 'End') {
            return places.value[places.value.length - 1] ?? null;
        }

        // Not ours: `undefined` leaves the key alone.
        return undefined;
    }

    function onPlaceKeydown(item: P, event: KeyboardEvent): void {
        if (!active.value || event.ctrlKey || event.metaKey || event.altKey) {
            return;
        }

        if (event.key === 'Enter' || event.key === ' ') {
            event.preventDefault();
            onInspect(
                item.element.id,
                event.currentTarget as InspectAnchor | null,
            );

            return;
        }

        const next = neighbour(item, event.key);

        if (next === undefined) {
            return;
        }

        // The arrows belong to the plan while a place has the focus: no page scroll.
        event.preventDefault();

        if (next !== null) {
            void focusPlace(next);
        }
    }

    return {
        tabStop,
        ringItem,
        placeElement,
        onPlaceFocus,
        onPlaceBlur,
        onPlaceKeydown,
    };
}
