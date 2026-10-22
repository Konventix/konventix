<script setup lang="ts">
import { computed } from 'vue';
import type { Reason } from './eligibility';
import { isSelectable } from './eligibility';
import { orientedCorner } from './geometry';
import { uprightFrame } from './labels';
import PlanShape from './PlanShape.vue';
import { STATE_FILL, tokenVar } from './tokens';
import type { Bbox, Orientation, Point } from './transform';
import { IDENTITY_ORIENTATION, unrotateVector } from './transform';

/**
 * One rendered place inside `SeatPlanScene.vue`'s world `<g>`: its fill by
 * state or category, a hatch pattern for anything not selectable, a corner
 * check badge for "mine" (state is never colour-only, ADR-0055 — "mine" is
 * selectable so it gets no hatch, and its fill alone was the one state
 * this component conveyed by colour only until the review that flagged
 * it), and the category's `<use>` symbol. Split out purely to keep the
 * scene's own file near the project's size guideline — the cursor, the
 * `<title>` tooltip and the `data-place-id`/`data-state` attributes
 * `SeatPickPageTest` reads stay on the `<g>` the scene renders around this
 * component.
 *
 * No per-seat `<text>` and no enlarged invisible hit circle any more
 * (2026-09-21 bugfix round): the label is the `<title>` tooltip on the
 * `<g>`, and the 44 px target is `hitTestPlaces` in the scene — a circle
 * per place swallowed its neighbours' taps by paint order in dense rows.
 *
 * Under a turned view (`orientation`, D-RES-02) the shape turns with the
 * world `<g>`, but the glyphs on it — the category symbol and the badge's
 * check — are counter-rotated about their own centre so they stay upright,
 * and the badge keeps the corner that is top-right *on screen*, not the
 * plan's. Unturned, the markup is what it always was.
 */
type Element = Konventix.Resources.Data.PlanElementData;
type Category = Konventix.Resources.Data.CategoryData;

const props = withDefaults(
    defineProps<{
        element: Element;
        origin: Point;
        box: Bbox;
        center: Point;
        category?: Category;
        reason: Reason;
        orientation?: Orientation;
    }>(),
    { orientation: () => IDENTITY_ORIENTATION },
);

const fill = computed(() => {
    switch (props.reason) {
        case 'mine':
            return STATE_FILL.mine;
        case 'taken':
            return STATE_FILL.taken;
        case 'unavailable':
        case 'row-reserved':
        case 'groups-reserved':
            return STATE_FILL.unavailable;
        default:
            return tokenVar(props.category?.token ?? null);
    }
});

const hatched = computed(() => !isSelectable(props.reason));

/** A place nobody may take at all — blocked, or kept for a row ticket or for groups (ADR-0090) — is cross-hatched; a taken one is hatched. */
const blocked = computed(
    () =>
        props.reason === 'unavailable' ||
        props.reason === 'row-reserved' ||
        props.reason === 'groups-reserved',
);

/** Two thirds the shorter side, so a symbol never overruns a narrow shape. */
const symbolSize = computed(
    () =>
        Math.min(
            props.box.maxX - props.box.minX,
            props.box.maxY - props.box.minY,
        ) * 0.6,
);

/**
 * A small check badge in the place's top-right corner for "mine" — a
 * symbol cue, not another fill, so it survives a colour-vision-impaired
 * or greyscale rendering the way the hatch already does for every
 * non-selectable state. Sized off the same shorter-side measure as the
 * category symbol, at roughly a third of it, with a ring wide enough to
 * read against any category fill.
 */
const badgeRadius = computed(() => symbolSize.value * 0.32);
const badgeCenter = computed(() => {
    const corner = orientedCorner(props.box, props.orientation, 'top-right');
    // 1.15 radii in from the corner, to the left and down on screen.
    const inset = unrotateVector(
        { x: -badgeRadius.value * 1.15, y: badgeRadius.value * 1.15 },
        props.orientation,
    );

    return { x: corner.x + inset.x, y: corner.y + inset.y };
});

/** `<use>` attributes that draw a glyph of `size` upright and centred on `centre`. */
function glyphFrame(centre: Point, size: number) {
    return uprightFrame(
        centre,
        { x: -size / 2, y: -size / 2 },
        props.orientation,
    );
}

const symbolFrame = computed(() => glyphFrame(props.center, symbolSize.value));
const badgeGlyphFrame = computed(() =>
    glyphFrame(badgeCenter.value, badgeRadius.value * 1.3),
);
</script>

<template>
    <PlanShape
        :shape="element.shape"
        :origin="origin"
        :rotation="element.rotation"
        :fill="fill"
        :stroke="
            reason === 'selected'
                ? STATE_FILL.selectedStroke
                : STATE_FILL.outline
        "
        :stroke-width="reason === 'selected' ? 80 : 15"
    />
    <PlanShape
        v-if="hatched"
        :shape="element.shape"
        :origin="origin"
        :rotation="element.rotation"
        :fill="blocked ? 'url(#seat-blocked)' : 'url(#seat-hatch)'"
    />
    <use
        v-if="category"
        :href="`#seat-symbol-${category.id}`"
        :x="symbolFrame.x"
        :y="symbolFrame.y"
        :transform="symbolFrame.transform"
        :width="symbolSize"
        :height="symbolSize"
        class="pointer-events-none text-text"
    />
    <g v-if="reason === 'mine'" class="pointer-events-none">
        <circle
            :cx="badgeCenter.x"
            :cy="badgeCenter.y"
            :r="badgeRadius"
            :fill="STATE_FILL.mine"
            :stroke="STATE_FILL.outline"
            stroke-width="15"
        />
        <use
            href="#seat-badge-mine"
            :x="badgeGlyphFrame.x"
            :y="badgeGlyphFrame.y"
            :transform="badgeGlyphFrame.transform"
            :width="badgeRadius * 1.3"
            :height="badgeRadius * 1.3"
            class="text-success-contrast"
        />
    </g>
</template>
