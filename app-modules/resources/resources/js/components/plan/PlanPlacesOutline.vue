<script setup lang="ts">
import { computed } from 'vue';
import { highlightBoxes, unionBbox } from './highlights';
import { CONTAINER_LABEL_MM, labelsVisible, uprightFrame } from './labels';
import { STATE_FILL } from './tokens';
import type { Orientation } from './transform';
import { IDENTITY_ORIENTATION } from './transform';

/**
 * One outline around some places, with a word at its top-left (ADR-0090,
 * D-RES-14): the public seat plan draws the viewer's own row with it ("Your
 * row") — the public document has no rows, so the places are named by id, the
 * ones the viewer's own answer gave (`MySeatplanData::$rowPlaceIds`).
 *
 * Drawn inside the scene's world `<g>` (the `#overlay` slot of `SeatPlanScene`)
 * in plan millimetres, with the label upright under every turn of the view
 * (D-RES-02, `uprightFrame`) and written only once it is legible at the zoom
 * (`labelsVisible`); the outline always shows. The outline is a solid accent
 * line and the label is text, so the row is never marked by colour alone
 * (BFSG). Decorative for assistive technology (`aria-hidden`) — the block says
 * the same in a line of text — and takes no pointer. Design tokens only.
 * Nothing is drawn for places the plan does not draw.
 */
type Document = Konventix.Resources.Data.PlanDocumentData;

const PAD_MM = 150;
const LABEL_LIFT_MM = 90;

const props = withDefaults(
    defineProps<{
        document: Document;
        placeIds: string[];
        label: string;
        pxPerUnit: number;
        zoom: number;
        orientation?: Orientation;
    }>(),
    { orientation: () => IDENTITY_ORIENTATION },
);

const outline = computed(() => {
    const box = unionBbox(
        highlightBoxes(props.document, props.placeIds).map((item) => item.box),
    );

    if (box === null) {
        return null;
    }

    const padded = {
        minX: box.minX - PAD_MM,
        minY: box.minY - PAD_MM,
        maxX: box.maxX + PAD_MM,
        maxY: box.maxY + PAD_MM,
    };

    return {
        box: padded,
        frame: uprightFrame(
            { x: padded.minX, y: padded.minY },
            { x: 0, y: -LABEL_LIFT_MM },
            props.orientation,
        ),
    };
});

const legible = computed(() =>
    labelsVisible(props.zoom, props.pxPerUnit, CONTAINER_LABEL_MM),
);
</script>

<template>
    <g
        v-if="outline"
        class="pointer-events-none"
        aria-hidden="true"
        data-places-outline
    >
        <rect
            :x="outline.box.minX"
            :y="outline.box.minY"
            :width="outline.box.maxX - outline.box.minX"
            :height="outline.box.maxY - outline.box.minY"
            rx="60"
            class="fill-none stroke-accent"
            stroke-width="3"
            vector-effect="non-scaling-stroke"
        />
        <g :transform="outline.frame.transform">
            <text
                v-if="legible"
                :x="outline.frame.x"
                :y="outline.frame.y"
                :font-size="CONTAINER_LABEL_MM * 0.75"
                :fill="STATE_FILL.text"
                :stroke="STATE_FILL.halo"
                font-weight="600"
                paint-order="stroke"
                stroke-width="60"
                data-places-outline-label
            >
                {{ label }}
            </text>
        </g>
    </g>
</template>
