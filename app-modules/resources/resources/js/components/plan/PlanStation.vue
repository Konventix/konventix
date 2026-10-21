<script setup lang="ts">
import { computed } from 'vue';
import { CONTAINER_LABEL_MM, uprightFrame } from './labels';
import { stationIcon, stationTitle } from './stationLabels';
import {
    arrowPath,
    labelSide,
    STATION_FILL,
    STATION_RADIUS_MM,
} from './stations';
import type { Orientation, Point } from './transform';
import { IDENTITY_ORIENTATION } from './transform';

/**
 * One station on the plan (ADR-0086, D-RES-01): a disc with its type's icon,
 * an arrow outside it that points where the station looks, and — once the
 * scene says a label is legible — its name on the side away from the arrow.
 * Drawn from the element and its already resolved world `origin` and
 * `heading` (`stations.ts`), non-interactive like the rest of
 * `PlanBackdrop.vue`: the picker only shows it, the editor selects it
 * through the document-level hit test.
 *
 * Under a turned view (`orientation`, D-RES-02) the disc and the arrow turn
 * with the plan — the arrow must keep pointing where the station looks — but
 * the icon and the name stay horizontal and are never mirrored: they sit in
 * one group counter-rotated about the station's centre (`uprightFrame` in
 * labels.ts), so they keep their place *on screen*. The name goes below the
 * disc on screen, or above it when the arrow points down. Unturned, the
 * group carries no transform.
 *
 * A station that is switched off is drawn muted and dashed, and says so in
 * its tooltip — state is never colour alone (BFSG). The type is told by its
 * icon.
 */
type Element = Konventix.Resources.Data.PlanElementData;

const props = withDefaults(
    defineProps<{
        element: Element;
        origin: Point;
        /** World heading, degrees clockwise from the plan's top edge. */
        heading: number;
        showLabel?: boolean;
        orientation?: Orientation;
    }>(),
    { showLabel: false, orientation: () => IDENTITY_ORIENTATION },
);

const radius = STATION_RADIUS_MM;
const iconSize = radius * 1.1;
const active = computed(() => props.element.active !== false);
const name = computed(() => props.element.label ?? '');
const icon = computed(() => stationIcon(props.element.stationType));
const title = computed(() =>
    stationTitle(
        name.value,
        props.element.stationType,
        props.heading,
        active.value,
    ),
);

/** Upright about the station's own centre (the local origin of the group below). */
const upright = computed(
    () =>
        uprightFrame({ x: 0, y: 0 }, { x: 0, y: 0 }, props.orientation)
            .transform,
);

/** Baseline of the name in the upright frame: under the disc, or over it away from a downward arrow. */
const labelY = computed(() =>
    labelSide(props.heading, props.orientation.quarterTurns) === 'above'
        ? -(radius + CONTAINER_LABEL_MM * 0.45)
        : radius + CONTAINER_LABEL_MM * 1.1,
);
</script>

<template>
    <g
        :data-station-id="element.id"
        :data-heading="heading"
        :opacity="active ? 1 : 0.55"
        class="pointer-events-none"
    >
        <title>{{ title }}</title>
        <g :transform="`translate(${origin.x} ${origin.y})`">
            <path
                :d="arrowPath(radius)"
                :transform="`rotate(${heading})`"
                :fill="STATION_FILL.arrow"
                data-station-arrow
            />
            <circle
                :r="radius"
                :fill="STATION_FILL.disc"
                :stroke="active ? STATION_FILL.ring : STATION_FILL.inactive"
                :stroke-width="40"
                :stroke-dasharray="active ? undefined : '120 80'"
            />
            <g :transform="upright" data-station-upright>
                <component
                    :is="icon"
                    :x="-iconSize / 2"
                    :y="-iconSize / 2"
                    :size="iconSize"
                    :color="STATION_FILL.text"
                />
                <text
                    v-if="showLabel && name !== ''"
                    :y="labelY"
                    text-anchor="middle"
                    :font-size="CONTAINER_LABEL_MM"
                    :fill="STATION_FILL.text"
                >
                    {{ name }}
                </text>
            </g>
        </g>
    </g>
</template>
