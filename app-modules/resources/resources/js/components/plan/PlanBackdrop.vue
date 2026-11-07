<script setup lang="ts">
import { computed } from 'vue';
import {
    absoluteOrigin,
    elementIndex,
    orientedCorner,
    shapeBbox,
    shapeCenter,
} from './geometry';
import {
    CONTAINER_LABEL_MM,
    annotationFrame,
    containerLabel,
    uprightFrame,
    placeLabel,
} from './labels';
import PlanShape from './PlanShape.vue';
import PlanStation from './PlanStation.vue';
import { stationHeading } from './stations';
import { STATE_FILL, tokenVar } from './tokens';
import type { Bbox, Orientation, Point } from './transform';
import { IDENTITY_ORIENTATION } from './transform';

/**
 * The scene's non-interactive layer (design §7.4): the millimetre grid,
 * zones (tinted by their category token, always labelled), groups and
 * fixtures (tables, counters, walls) labelled once the scene says a
 * `CONTAINER_LABEL_MM` label is legible (`showLabels`, 2026-09-21 bugfix
 * round — places lost their own `<text>` to a hover tooltip, so the rows
 * and tables around them carry the orientation), and free-text
 * annotations. Split out of `SeatPlanScene.vue` purely for size — nothing
 * here reads state or emits; only the scene's places respond to a pointer.
 *
 * Under a turned view (`orientation`, D-RES-02) the shapes turn with the
 * world `<g>` but every text stays horizontal: each label is hung on the
 * world point where its place on *screen* is — the group's name on the
 * corner that is top-left on screen, so it stays above the group — and
 * counter-rotated about it (`uprightFrame` in labels.ts). Unturned, the
 * markup is what it always was. The labels still sit on the *unrotated*
 * box of an element that is itself rotated in the document (see the
 * `geometry.ts` docblock); that is a separate, older limitation.
 */
type Document = Konventix.Resources.Data.PlanDocumentData;
type Element = Konventix.Resources.Data.PlanElementData;
// local-type: an element with its computed placement on the sheet, derived in the component
type Placed = { element: Element; origin: Point; center: Point; box: Bbox };

const props = withDefaults(
    defineProps<{
        document: Document;
        showLabels?: boolean;
        orientation?: Orientation;
    }>(),
    { showLabels: true, orientation: () => IDENTITY_ORIENTATION },
);

const index = computed(() => elementIndex(props.document));

function place(element: Element): Placed {
    const origin = absoluteOrigin(element, index.value);

    return {
        element,
        origin,
        center: shapeCenter(element.shape, origin),
        box: shapeBbox(element.shape, origin),
    };
}

const zones = computed(() =>
    props.document.elements
        .filter((e) => e.kind === 'zone')
        .map(place)
        .map((zone) => ({
            ...zone,
            // Inside the zone's top-left corner as seen on screen.
            frame: uprightFrame(
                orientedCorner(zone.box, props.orientation, 'top-left'),
                { x: 200, y: 500 },
                props.orientation,
            ),
        })),
);
const groups = computed(() =>
    props.document.elements
        .filter((e) => e.kind === 'group')
        .map(place)
        .map((group) => ({
            ...group,
            // Just above the group's top-left corner as seen on screen.
            frame: uprightFrame(
                orientedCorner(group.box, props.orientation, 'top-left'),
                { x: 0, y: -CONTAINER_LABEL_MM / 4 },
                props.orientation,
            ),
        })),
);
const fixtures = computed(() =>
    props.document.elements
        .filter((e) => e.kind === 'fixture')
        .map(place)
        .map((fixture) => ({
            ...fixture,
            // Centred on the fixture, a third of a label height below its middle.
            frame: uprightFrame(
                fixture.center,
                { x: 0, y: CONTAINER_LABEL_MM / 3 },
                props.orientation,
            ),
        })),
);
const annotations = computed(() =>
    props.document.elements
        .filter((e) => e.kind === 'annotation')
        .map(place)
        .map((note) => ({
            ...note,
            frame: annotationFrame(
                note.origin,
                note.element.text ?? '',
                note.element.fontSizeMm ?? 300,
                props.orientation,
            ),
        })),
);
// Stations (ADR-0086): drawn by `PlanStation.vue` from the world origin and
// the world heading, on top of everything else this layer draws.
const stations = computed(() =>
    props.document.elements
        .filter((e) => e.kind === 'station')
        .map((element) => ({
            element,
            origin: absoluteOrigin(element, index.value),
            heading: stationHeading(element, index.value),
        })),
);
</script>

<template>
    <g>
        <rect
            x="-100000"
            y="-100000"
            width="200000"
            height="200000"
            fill="url(#seat-grid)"
        />

        <g v-for="zone in zones" :key="zone.element.id">
            <PlanShape
                :shape="zone.element.shape"
                :origin="zone.origin"
                :rotation="zone.element.rotation"
                :fill="tokenVar(zone.element.token)"
                :stroke="STATE_FILL.outline"
                :stroke-width="20"
                :opacity="0.12"
            />
            <text
                :x="zone.frame.x"
                :y="zone.frame.y"
                :transform="zone.frame.transform"
                font-size="400"
                :fill="STATE_FILL.text"
            >
                {{ zone.element.label ?? zone.element.ref ?? '' }}
            </text>
        </g>

        <g v-for="fixture in fixtures" :key="fixture.element.id">
            <PlanShape
                :shape="fixture.element.shape"
                :origin="fixture.origin"
                :rotation="fixture.element.rotation"
                :fill="STATE_FILL.zone"
                :stroke="STATE_FILL.outline"
                :stroke-width="20"
            />
            <text
                v-if="showLabels && placeLabel(fixture.element) !== ''"
                :x="fixture.frame.x"
                :y="fixture.frame.y"
                :transform="fixture.frame.transform"
                text-anchor="middle"
                :font-size="CONTAINER_LABEL_MM"
                :fill="STATE_FILL.textMuted"
                class="pointer-events-none"
            >
                {{ placeLabel(fixture.element) }}
            </text>
        </g>

        <!-- Just above each group's box, so a row's name never sits on its seats. -->
        <g v-if="showLabels" class="pointer-events-none">
            <text
                v-for="group in groups"
                :key="group.element.id"
                :x="group.frame.x"
                :y="group.frame.y"
                :transform="group.frame.transform"
                :font-size="CONTAINER_LABEL_MM"
                :fill="STATE_FILL.textMuted"
            >
                {{ containerLabel(group.element, $t('Group')) }}
            </text>
        </g>

        <text
            v-for="note in annotations"
            :key="note.element.id"
            :x="note.frame.x"
            :y="note.frame.y"
            :transform="note.frame.transform"
            :text-anchor="note.frame.textAnchor"
            :font-size="note.element.fontSizeMm ?? 300"
            :fill="STATE_FILL.textMuted"
        >
            {{ note.element.text ?? '' }}
        </text>

        <PlanStation
            v-for="station in stations"
            :key="station.element.id"
            :element="station.element"
            :origin="station.origin"
            :heading="station.heading"
            :show-label="showLabels"
            :orientation="orientation"
        />
    </g>
</template>
