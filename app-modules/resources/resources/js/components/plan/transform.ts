/**
 * Pan/zoom/orientation for the seat plan scene as one world transform
 * (design §7.4; D-RES-02).
 *
 * The SVG keeps a fixed viewBox of the plan's size in millimetres and
 * every element sits inside one `<g :transform="worldTransform(...)">`.
 * LanCore first mutated the viewBox and measured the cost — every
 * pointermove re-laid out every child (text metrics, stroke widths, hit
 * testing) — before moving to a single transform on one element, which the
 * browser composites (EditorCanvas.vue:29-47). Ported here with mm units.
 *
 * Mapping, with `c` the viewBox centre and `R` the orientation (a turn of
 * `quarterTurns` × 90° clockwise on screen, y down):
 *   svg   = R · (world - pan) * zoom + c
 *   world = R⁻¹ · (svg - c) / zoom + pan
 * so `pan` is the world point shown at the centre of the viewport and the
 * pivot of a turn is that centre (D-RES-02). The orientation is a pure view
 * transform: the plan document is never rotated, only the way it is drawn.
 * It is not part of `View` — the host owns it, pan and zoom stay valid
 * across a turn — and `R` is the identity by default, so every caller that
 * never heard of it gets the transform it always had, down to the string.
 *
 * `viewport` is always the viewBox the SVG actually renders. A quarter or
 * three-quarter turn swaps the page's width and height, so the scene passes
 * `orientedViewport(page, orientation)`; the fit functions compare that
 * viewport with the *rotated* extent of the content.
 *
 * Pure functions; the scene owns the reactive state.
 */
export type Point = { x: number; y: number };
export type View = { panX: number; panY: number; zoom: number };
export type Viewport = { width: number; height: number };
export type Bbox = { minX: number; minY: number; maxX: number; maxY: number };

/** The view's rotation, a whole number of clockwise quarter turns (D-RES-02: 90° steps only, no mirror). */
export type QuarterTurns = 0 | 1 | 2 | 3;
export type Orientation = { quarterTurns: QuarterTurns };

export const IDENTITY_ORIENTATION: Orientation = { quarterTurns: 0 };

export const MAX_ZOOM = 8;
export const ABSOLUTE_MIN_ZOOM = 0.05;
export const FIT_PADDING = 1.2;

/** A plan smaller than this still gets a sensible fit (LanCore's 200-unit floor, in mm). */
const MIN_FIT_EXTENT_MM = 1000;

export function viewCenter(viewport: Viewport): Point {
    return { x: viewport.width / 2, y: viewport.height / 2 };
}

/** Any whole number of quarter turns (negative ones too) as 0..3. */
export function normalizeQuarterTurns(turns: number): QuarterTurns {
    if (!Number.isFinite(turns)) {
        return 0;
    }

    return (((Math.round(turns) % 4) + 4) % 4) as QuarterTurns;
}

export function orientationOf(turns: number): Orientation {
    const quarterTurns = normalizeQuarterTurns(turns);

    return quarterTurns === 0 ? IDENTITY_ORIENTATION : { quarterTurns };
}

/** `orientation` turned a further `delta` quarter turns (positive clockwise). */
export function rotateOrientation(
    orientation: Orientation,
    delta: number,
): Orientation {
    return orientationOf(orientation.quarterTurns + delta);
}

export function isIdentityOrientation(orientation: Orientation): boolean {
    return orientation.quarterTurns === 0;
}

/** 0, 90, 180 or 270 — the clockwise angle the plan is drawn at. */
export function orientationDegrees(orientation: Orientation): number {
    return orientation.quarterTurns * 90;
}

/**
 * `[a, b, c, d]` of R in the SVG convention, `x' = a x + c y`,
 * `y' = b x + d y`: the exact integers of `rotate(90 · quarterTurns)`, so a
 * turn never carries the 1e-16 residue of a cosine.
 */
const ROTATION: Record<
    QuarterTurns,
    readonly [number, number, number, number]
> = {
    0: [1, 0, 0, 1],
    1: [0, 1, -1, 0],
    2: [-1, 0, 0, -1],
    3: [0, -1, 1, 0],
};

/** Never `-0`: it prints as "0" but fails `toEqual`, and a transform string must stay stable. */
function clean(value: number): number {
    return value === 0 ? 0 : value;
}

/** `R · v` — the direction `v` points in once the plan is turned. */
export function rotateVector(v: Point, orientation: Orientation): Point {
    const [a, b, c, d] = ROTATION[orientation.quarterTurns];

    return { x: clean(a * v.x + c * v.y), y: clean(b * v.x + d * v.y) };
}

/** `R⁻¹ · v` — the plan direction a turned screen direction `v` came from. */
export function unrotateVector(v: Point, orientation: Orientation): Point {
    const [a, b, c, d] = ROTATION[orientation.quarterTurns];

    return { x: clean(a * v.x + b * v.y), y: clean(c * v.x + d * v.y) };
}

/**
 * The viewBox of a plan page under `orientation`: a quarter or
 * three-quarter turn swaps width and height. Returns `page` itself when
 * nothing swaps.
 */
export function orientedViewport(
    page: Viewport,
    orientation: Orientation,
): Viewport {
    return orientation.quarterTurns % 2 === 0
        ? page
        : { width: page.height, height: page.width };
}

/** The width and height `bbox` covers once turned — swapped for an odd number of quarter turns. */
export function rotatedExtent(
    bbox: Bbox,
    orientation: Orientation,
): { width: number; height: number } {
    const width = bbox.maxX - bbox.minX;
    const height = bbox.maxY - bbox.minY;

    return orientation.quarterTurns % 2 === 0
        ? { width, height }
        : { width: height, height: width };
}

function matrix(
    a: number,
    b: number,
    c: number,
    d: number,
    e: number,
    f: number,
): string {
    return `matrix(${a} ${b} ${c} ${d} ${clean(e)} ${clean(f)})`;
}

/**
 * The `transform` of the world `<g>`. The identity keeps the string it
 * always had (`translate(tx ty) scale(zoom)`); a turn is one exact
 * `matrix()` of `R · zoom` and `c - R · zoom · pan`.
 */
export function worldTransform(
    view: View,
    viewport: Viewport,
    orientation: Orientation = IDENTITY_ORIENTATION,
): string {
    const c = viewCenter(viewport);

    if (isIdentityOrientation(orientation)) {
        const tx = c.x - view.panX * view.zoom;
        const ty = c.y - view.panY * view.zoom;

        return `translate(${tx} ${ty}) scale(${view.zoom})`;
    }

    const [a, b, cc, d] = ROTATION[orientation.quarterTurns];
    const z = view.zoom;

    return matrix(
        a * z,
        b * z,
        cc * z,
        d * z,
        c.x - z * (a * view.panX + cc * view.panY),
        c.y - z * (b * view.panX + d * view.panY),
    );
}

/**
 * The `transform` that stands a label of the world `<g>` upright again:
 * `R⁻¹` about `anchor`, so what is drawn at the local origin sits on
 * `anchor`, reads horizontally and scales with the zoom only. `undefined`
 * (no attribute) for the identity. Labels are never turned or mirrored
 * with the plan (D-RES-02).
 */
export function counterRotation(
    anchor: Point,
    orientation: Orientation,
): string | undefined {
    if (isIdentityOrientation(orientation)) {
        return undefined;
    }

    const [a, b, c, d] =
        ROTATION[normalizeQuarterTurns(-orientation.quarterTurns)];

    return matrix(a, b, c, d, anchor.x, anchor.y);
}

export function worldToSvg(
    world: Point,
    view: View,
    viewport: Viewport,
    orientation: Orientation = IDENTITY_ORIENTATION,
): Point {
    const c = viewCenter(viewport);
    const turned = rotateVector(
        { x: world.x - view.panX, y: world.y - view.panY },
        orientation,
    );

    return {
        x: turned.x * view.zoom + c.x,
        y: turned.y * view.zoom + c.y,
    };
}

export function svgToWorld(
    svg: Point,
    view: View,
    viewport: Viewport,
    orientation: Orientation = IDENTITY_ORIENTATION,
): Point {
    const c = viewCenter(viewport);
    const unturned = unrotateVector(
        { x: (svg.x - c.x) / view.zoom, y: (svg.y - c.y) / view.zoom },
        orientation,
    );

    return { x: unturned.x + view.panX, y: unturned.y + view.panY };
}

/**
 * The pan for a drag from `startSvg` to `currentSvg`, both in raw viewBox
 * coordinates, against the pan and zoom captured at pointer-down.
 *
 * Raw coordinates on purpose (EditorCanvas.vue:421-431): converting the
 * pointer to world space reads the pan being written, so each frame's
 * delta is measured against a frame that already moved — one frame of
 * under-correction per frame, which reads as jitter. Under a turn the
 * screen delta is carried back into the plan with `R⁻¹`: dragging right on
 * screen must move the plan right whichever way it is turned.
 */
export function panFrom(
    startSvg: Point,
    currentSvg: Point,
    startPan: Point,
    zoom: number,
    orientation: Orientation = IDENTITY_ORIENTATION,
): Point {
    const delta = unrotateVector(
        { x: currentSvg.x - startSvg.x, y: currentSvg.y - startSvg.y },
        orientation,
    );

    return {
        x: startPan.x - delta.x / zoom,
        y: startPan.y - delta.y / zoom,
    };
}

export function clampZoom(
    zoom: number,
    minZoom: number,
    maxZoom: number = MAX_ZOOM,
): number {
    return Math.min(Math.max(zoom, minZoom), maxZoom);
}

/**
 * Zoom by `factor` with the world point `anchor` staying where it is on
 * screen (EditorCanvas.vue:471-497). Returns the same object when the
 * clamp swallows the whole step, so a watcher can skip a no-op. The
 * anchor is a world point and the orientation is fixed during the step,
 * so the pan arithmetic needs no `R` and holds for every turn.
 */
export function zoomAt(
    view: View,
    anchor: Point,
    factor: number,
    minZoom: number,
    maxZoom: number = MAX_ZOOM,
): View {
    const zoom = clampZoom(view.zoom * factor, minZoom, maxZoom);
    const actual = zoom / view.zoom;

    if (actual === 1) {
        return view;
    }

    return {
        zoom,
        panX: anchor.x + (view.panX - anchor.x) / actual,
        panY: anchor.y + (view.panY - anchor.y) / actual,
    };
}

/**
 * The zoom at which `bbox`, turned by `orientation`, fills `viewport` with
 * `padding` to spare. `viewport` is the rendered viewBox (see the module
 * docblock), so with the page swapped and the extent rotated the answer is
 * the same for all four turns — the plan fits the page whichever way up it
 * is drawn.
 */
export function fitZoom(
    bbox: Bbox,
    viewport: Viewport,
    padding: number = FIT_PADDING,
    orientation: Orientation = IDENTITY_ORIENTATION,
): number {
    const extent = rotatedExtent(bbox, orientation);
    const width = Math.max(extent.width, MIN_FIT_EXTENT_MM);
    const height = Math.max(extent.height, MIN_FIT_EXTENT_MM);

    return Math.min(
        viewport.width / (width * padding),
        viewport.height / (height * padding),
    );
}

/**
 * The zoom below which nothing more comes into view: the plan just fits
 * with padding. Capped at 1 so a tiny plan still opens at full size and
 * floored so a degenerate one never yields zero (useEditorStore.ts:62-122).
 */
export function minZoomFor(
    bbox: Bbox | null,
    viewport: Viewport,
    padding: number = FIT_PADDING,
    orientation: Orientation = IDENTITY_ORIENTATION,
): number {
    if (bbox === null) {
        return ABSOLUTE_MIN_ZOOM;
    }

    return Math.max(
        ABSOLUTE_MIN_ZOOM,
        Math.min(fitZoom(bbox, viewport, padding, orientation), 1),
    );
}

/**
 * The view that shows `bbox` whole. The pan is the box's centre in world
 * coordinates whichever way the plan is turned: a turn is about the view
 * centre, which the pan occupies.
 */
export function fitToBbox(
    bbox: Bbox,
    viewport: Viewport,
    options: {
        padding?: number;
        minZoom?: number;
        maxZoom?: number;
        orientation?: Orientation;
    } = {},
): View {
    const {
        padding = FIT_PADDING,
        minZoom = ABSOLUTE_MIN_ZOOM,
        maxZoom = MAX_ZOOM,
        orientation = IDENTITY_ORIENTATION,
    } = options;

    return {
        panX: (bbox.minX + bbox.maxX) / 2,
        panY: (bbox.minY + bbox.maxY) / 2,
        zoom: clampZoom(
            fitZoom(bbox, viewport, padding, orientation),
            minZoom,
            maxZoom,
        ),
    };
}

function distance(a: Point, b: Point): number {
    return Math.hypot(b.x - a.x, b.y - a.y);
}

function midpoint(a: Point, b: Point): Point {
    return { x: (a.x + b.x) / 2, y: (a.y + b.y) / 2 };
}

/**
 * Two-finger pinch from the view at gesture start: the zoom scales by the
 * ratio of finger distances, and the world point that was under the start
 * midpoint is placed under the current midpoint — so a pinch that also
 * drifts pans as well. All points are raw viewBox coordinates; the drift
 * is carried into the plan with `R⁻¹` like a drag's.
 */
export function pinch(
    start: View,
    startA: Point,
    startB: Point,
    nowA: Point,
    nowB: Point,
    viewport: Viewport,
    minZoom: number,
    maxZoom: number = MAX_ZOOM,
    orientation: Orientation = IDENTITY_ORIENTATION,
): View {
    const startDistance = distance(startA, startB);

    if (startDistance === 0) {
        return start;
    }

    const zoom = clampZoom(
        start.zoom * (distance(nowA, nowB) / startDistance),
        minZoom,
        maxZoom,
    );
    const anchorWorld = svgToWorld(
        midpoint(startA, startB),
        start,
        viewport,
        orientation,
    );
    const nowMid = midpoint(nowA, nowB);
    const c = viewCenter(viewport);
    const offset = unrotateVector(
        { x: (nowMid.x - c.x) / zoom, y: (nowMid.y - c.y) / zoom },
        orientation,
    );

    return {
        zoom,
        panX: anchorWorld.x - offset.x,
        panY: anchorWorld.y - offset.y,
    };
}
