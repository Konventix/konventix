<script setup lang="ts">
import { computed } from 'vue';
import {
    absoluteOrigin,
    elementIndex,
    shapeBbox,
    shapeCenter,
} from './geometry';
import {
    GLYPH_WIDTH_EM,
    LABEL_MIN_PX,
    TEXT_MIDDLE_EM,
    uprightFrame,
} from './labels';
import type { SeatOverlay } from './seatOverlays';
import {
    MIN_LABEL_CHARS,
    fitHandle,
    fitLabel,
    seatLabelMetrics,
    seatOverlayStatus,
    seatOverlayText,
    statusMarker,
} from './seatOverlays';
import { STATE_FILL } from './tokens';
import type { Orientation } from './transform';

/**
 * The overlay's words on the seats (F3d, D-RES-05): the occupant's name, team
 * or competition status written into each occupied place, drawn inside the
 * scene's world `<g>` (the `#overlay` slot of `SeatPlanScene`) in plan
 * millimetres, so a label grows with the zoom like the seat it sits on.
 *
 * - **Horizontal under every turn** (D-RES-02): each label hangs on its seat's
 *   centre and is counter-rotated about it (`uprightFrame`), its size taken
 *   from the seat as drawn — a quarter turn swaps the seat's width and height
 *   on screen (`seatLabelMetrics`) — and cut to fit (`fitLabel`).
 * - **Readable on a beamer**: dark text on a halo of the surface colour
 *   (`paint-order: stroke`), so it reads on a seat's fill and across its
 *   edge. A label smaller than `LABEL_MIN_PX` on screen is not drawn there
 *   (`hidden`), but is printed (`print:inline`): the sheet is laid out anew
 *   and a label too small for the overview on screen is legible on paper.
 * - **Status** adds a marker before the word — a filled dot while the entry
 *   is in play or still to come, a ring once it is over (`statusMarker`), so
 *   shape and word carry it, not colour alone. The legend explains them.
 *
 * `words` (ADR-0089) is the public seat plan's use of the same labels: the
 * words to write on a place by its id — the handles of the people who agreed
 * to be named — instead of an overlay read from an occupancy. They are drawn
 * the same way (upright, fitted, hidden where too small, printed) except that
 * a handle is never shortened to initials (`fitHandle`).
 *
 * Decorative for assistive technology (`aria-hidden`): the place list and the
 * details say the same in full sentences. Nothing here takes a pointer.
 */
type Document = Konventix.Resources.Data.PlanDocumentData;
type OccupancyPlace = Konventix.Resources.Data.PlanOccupancyPlaceData;

const props = defineProps<{
    document: Document;
    occupancy?: Record<string, OccupancyPlace>;
    overlay?: SeatOverlay;
    /** Words by place id, written as they are; they replace the overlay. */
    words?: Record<string, string>;
    orientation: Orientation;
    /** Screen pixels per plan millimetre at zoom 1 (the scene's). */
    pxPerUnit: number;
    zoom: number;
}>();

// local-type: the label the component draws on a place, derived from the document and occupancy
type Label = {
    id: string;
    text: string;
    x: number;
    y: number;
    transform: string | undefined;
    fontMm: number;
    legible: boolean;
    marker: { cx: number; r: number; filled: boolean; color: string } | null;
};

const index = computed(() => elementIndex(props.document));

const labels = computed<Label[]>(() => {
    const overlay = props.overlay ?? 'none';
    const occupancy = props.occupancy ?? {};

    if (props.words === undefined && overlay === 'none') {
        return [];
    }

    const result: Label[] = [];

    for (const element of props.document.elements) {
        if (element.kind !== 'place') {
            continue;
        }

        const entry = occupancy[element.id];
        const raw =
            props.words === undefined
                ? seatOverlayText(overlay, entry)
                : (props.words[element.id] ?? null);

        if (raw === null || raw.trim() === '') {
            continue;
        }

        const origin = absoluteOrigin(element, index.value);
        const box = shapeBbox(element.shape, origin);
        const center = shapeCenter(element.shape, origin);
        const status =
            props.words === undefined
                ? seatOverlayStatus(overlay, entry)
                : null;

        // The marker takes a slot of its own before the word.
        const plain = seatLabelMetrics(box, props.orientation.quarterTurns);
        const reserve = status === null ? 0 : plain.fontMm * 1.1;
        const { fontMm, maxChars } =
            status === null
                ? plain
                : seatLabelMetrics(
                      box,
                      props.orientation.quarterTurns,
                      reserve,
                  );

        if (maxChars < MIN_LABEL_CHARS) {
            continue;
        }

        const text =
            props.words === undefined
                ? fitLabel(raw, maxChars)
                : fitHandle(raw, maxChars);

        if (text === null) {
            continue;
        }

        const frame = uprightFrame(
            center,
            { x: reserve / 2, y: fontMm * TEXT_MIDDLE_EM },
            props.orientation,
        );
        const textWidth = Array.from(text).length * fontMm * GLYPH_WIDTH_EM;
        const marker =
            status === null
                ? null
                : {
                      ...statusMarker(status),
                      cx: frame.x - textWidth / 2 - fontMm * 0.45,
                      r: fontMm * 0.32,
                  };

        result.push({
            id: element.id,
            text,
            x: frame.x,
            y: frame.y,
            transform: frame.transform,
            fontMm,
            legible: fontMm * props.pxPerUnit * props.zoom >= LABEL_MIN_PX,
            marker,
        });
    }

    return result;
});
</script>

<template>
    <g
        class="pointer-events-none [print-color-adjust:exact]"
        aria-hidden="true"
        data-seat-labels
        :data-overlay="words === undefined ? (overlay ?? 'none') : 'handles'"
    >
        <g
            v-for="label in labels"
            :key="label.id"
            :transform="label.transform"
            :class="label.legible ? undefined : 'hidden print:inline'"
            :data-seat-label="label.id"
        >
            <circle
                v-if="label.marker"
                :cx="label.marker.cx"
                :cy="label.y - label.fontMm * TEXT_MIDDLE_EM"
                :r="label.marker.r"
                :fill="
                    label.marker.filled ? label.marker.color : STATE_FILL.halo
                "
                :stroke="label.marker.color"
                :stroke-width="label.fontMm * 0.12"
            />
            <text
                :x="label.x"
                :y="label.y"
                text-anchor="middle"
                :font-size="label.fontMm"
                font-weight="600"
                :fill="STATE_FILL.text"
                :stroke="STATE_FILL.halo"
                :stroke-width="label.fontMm * 0.22"
                stroke-linejoin="round"
                paint-order="stroke"
            >
                {{ label.text }}
            </text>
        </g>
    </g>
</template>
