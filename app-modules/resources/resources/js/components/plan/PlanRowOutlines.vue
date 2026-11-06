<script setup lang="ts">
import { computed } from 'vue';
import type { Bbox } from './geometry';
import { absoluteBbox } from './geometry';
import { CONTAINER_LABEL_MM, labelsVisible, uprightFrame } from './labels';
import { rowTags } from './rowLabels';
import { STATE_FILL } from './tokens';
import type { Orientation } from './transform';
import { IDENTITY_ORIENTATION } from './transform';

/**
 * Each row of the plan as an outline around its places with its label at the
 * top-left (ADR-0090, D-RES-09), drawn inside the scene's world `<g>` (the
 * `#overlay` slot of `SeatPlanScene`) in plan millimetres. The label is
 * upright under every turn of the view (D-RES-02): it hangs on the outline's
 * top-left corner and is counter-rotated about it (`uprightFrame`), so a
 * plan shown turned still reads left to right; the editor stays in plan
 * orientation, where the group carries no transform.
 *
 * "Groups only" and a held or booked row are written after the label as text
 * tags — never colour alone (BFSG) — and a booked row's outline is solid
 * where a free row's is dashed. Only design tokens; the selected row takes
 * the accent. The labels appear once they are legible at the zoom
 * (`labelsVisible`); the outline always does. Decorative for assistive
 * technology (`aria-hidden`): the element tree lists the rows in words.
 * Nothing here takes a pointer.
 *
 * A booked row's group name (D-RES-14, the buyer's clan or team) is written
 * after the tags where the console knows it; the public plan draws no rows.
 */
type Document = Konventix.Resources.Data.PlanDocumentData;
type RowState = Konventix.Resources.Data.SeatRowStateData;

const PAD_MM = 150;
const LABEL_LIFT_MM = 90;

const props = withDefaults(
    defineProps<{
        document: Document;
        rowStates: Record<string, RowState>;
        selectedRowId: string | null;
        pxPerUnit: number;
        zoom: number;
        orientation?: Orientation;
    }>(),
    { orientation: () => IDENTITY_ORIENTATION },
);

// local-type: the outline the component draws around a row, derived from the plan document
type Outline = {
    id: string;
    box: Bbox;
    text: string;
    booked: boolean;
    selected: boolean;
    frame: ReturnType<typeof uprightFrame>;
};

const outlines = computed<Outline[]>(() => {
    const boxes = new Map<string, Bbox>();

    for (const element of props.document.elements) {
        if (element.kind !== 'place' || element.seatRowId === null) {
            continue;
        }

        const box = absoluteBbox(props.document, element.id);
        const known = boxes.get(element.seatRowId);

        boxes.set(
            element.seatRowId,
            known
                ? {
                      minX: Math.min(known.minX, box.minX),
                      minY: Math.min(known.minY, box.minY),
                      maxX: Math.max(known.maxX, box.maxX),
                      maxY: Math.max(known.maxY, box.maxY),
                  }
                : box,
        );
    }

    return props.document.seatRows.flatMap((row): Outline[] => {
        const box = boxes.get(row.id);

        if (!box) {
            return [];
        }

        const padded = {
            minX: box.minX - PAD_MM,
            minY: box.minY - PAD_MM,
            maxX: box.maxX + PAD_MM,
            maxY: box.maxY + PAD_MM,
        };
        const rowState = props.rowStates[row.id];
        const state = rowState?.state ?? null;
        const tags = rowTags(row.groupsOnly, state);

        return [
            {
                id: row.id,
                box: padded,
                text: [row.label, ...tags, rowState?.groupName]
                    .filter((part): part is string => !!part)
                    .join(' · '),
                booked: state === 'booked' || state === 'held',
                selected: row.id === props.selectedRowId,
                frame: uprightFrame(
                    { x: padded.minX, y: padded.minY },
                    { x: 0, y: -LABEL_LIFT_MM },
                    props.orientation,
                ),
            },
        ];
    });
});

const legible = computed(() =>
    labelsVisible(props.zoom, props.pxPerUnit, CONTAINER_LABEL_MM),
);
</script>

<template>
    <g class="pointer-events-none" aria-hidden="true" data-row-outlines>
        <g
            v-for="outline in outlines"
            :key="outline.id"
            :data-row-id="outline.id"
        >
            <rect
                :x="outline.box.minX"
                :y="outline.box.minY"
                :width="outline.box.maxX - outline.box.minX"
                :height="outline.box.maxY - outline.box.minY"
                rx="60"
                class="fill-none"
                :class="
                    outline.selected ? 'stroke-accent' : 'stroke-text-muted'
                "
                :stroke-width="outline.booked ? 2.5 : 1.5"
                :stroke-dasharray="outline.booked ? undefined : '8 5'"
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
                    :font-weight="outline.selected ? 600 : 400"
                    paint-order="stroke"
                    stroke-width="60"
                    data-row-label
                >
                    {{ outline.text }}
                </text>
            </g>
        </g>
    </g>
</template>
