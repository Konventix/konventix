import { trans, transChoice } from 'laravel-vue-i18n';
import type { Orientation, Point } from './transform';
import { counterRotation, isIdentityOrientation } from './transform';

/**
 * Label visibility and the sentences the live region speaks (design §7.4:
 * labels hidden below a zoom threshold; `role="status"` announcements).
 * Per-place `<text>` at every zoom was a measurable DOM cost in LanCore
 * (EditorCanvas.vue:639-674 rendered one per seat); here they only exist
 * once they are legible.
 */
export const LABEL_MIN_PX = 9;
export const DEFAULT_LABEL_MM = 250;
/**
 * Group and fixture labels in `PlanBackdrop.vue` (2026-09-21 bugfix round):
 * places carry no `<text>` any more — their label is the native `<title>`
 * tooltip and `aria-label` on the place `<g>` — so the containers around
 * them name the rows and tables instead, at a size that stays legible one
 * zoom step further out than a place label would.
 */
export const CONTAINER_LABEL_MM = 400;

/**
 * 2026-09-10 batch amendment, ahead of design §12b/#282's quota mechanism:
 * a category with nothing free is its own explicit state, never a bare
 * validation error met only after trying to pick. One function so the
 * picker (`Pick.vue`) and "Meine Registrierung" (`SeatSummarySlot.vue`)
 * never word it differently for the same claim.
 *
 * #282, 2026-09-24: the state is now explicit rather than generic — it
 * names the claim's categories (`SeatClaimData.categoryNames` /
 * `SeatSummaryData.categoryNames`, both read from `ResourceType`) and says
 * what happens next: the organisers see the shortage, and a place that
 * frees up is offered automatically. `categoryNames` can be empty (a
 * category deleted out from under a still-open claim, or neither surface's
 * caller could resolve one), in which case the sentence drops the
 * parenthetical list rather than print an empty `()`.
 */
export function noFreePlacesMessage(categoryNames: string[]): string {
    return categoryNames.length > 0
        ? trans(
              'Your categories (:categories) are full right now. The organisers can see the shortage; a place that frees up is offered automatically.',
              { categories: categoryNames.join(', ') },
          )
        : trans(
              'Your categories are full right now. The organisers can see the shortage; a place that frees up is offered automatically.',
          );
}

/** The heading over the explicit "category full" banner (#282, 2026-09-24). */
export function categoryFullTitle(): string {
    return trans('Category full');
}

/**
 * Item 1 of the 2026-09-10 fix wave (#278): an `assign`-mode claim is
 * placed by the organiser, never by the registrant — the picker must not
 * render for one, and "Meine Registrierung" must not offer to open it.
 * One function, the same pattern as `noFreePlacesMessage`, so `Pick.vue`
 * and `SeatSummarySlot.vue` say the same true, calm thing rather than two
 * separately worded guesses.
 */
export function assignedByOrganiserMessage(): string {
    return trans('Your seat will be assigned by the organiser.');
}

/**
 * The note on every participant surface of a closed event (D-RES-15, ADR-0092):
 * the picker, the ticket page and "Meine Registrierung" say it in the same
 * words the server's refusal (`ClosedEventSeats::message()`) uses, so a buyer
 * who somehow posts anyway reads the same sentence.
 */
export function eventClosedMessage(): string {
    return trans('This event is over, so its seats can no longer change.');
}

/**
 * Where an upright `<text>` or glyph goes when the plan is turned (D-RES-02:
 * labels stay horizontal, they are never turned or mirrored with the plan).
 * The
 * anchor is a world point — the one the caller picked so the label keeps
 * its place on *screen*, e.g. `orientedCorner()` for "above the group" —
 * and `offset` is the label's offset from it in screen directions (down is
 * +y, right is +x). The identity gives plain `x`/`y` and no `transform`,
 * so an unturned plan renders the markup it always did; a turn puts the
 * text at `offset` inside a frame counter-rotated about the anchor
 * (`counterRotation`).
 */
export type UprightFrame = {
    x: number;
    y: number;
    transform: string | undefined;
};

export function uprightFrame(
    anchor: Point,
    offset: Point,
    orientation: Orientation,
): UprightFrame {
    const transform = counterRotation(anchor, orientation);

    return transform === undefined
        ? { x: anchor.x + offset.x, y: anchor.y + offset.y, transform }
        : { x: offset.x, y: offset.y, transform };
}

/** The width of an average glyph in ems: the SVG has no text metrics before layout, so a turned annotation is centred on an estimate. */
export const GLYPH_WIDTH_EM = 0.55;
/** From the baseline up to the middle of lower-case text, in ems. */
export const TEXT_MIDDLE_EM = 0.35;

/**
 * A free-text annotation is drawn from its origin to the right, which no
 * single upright anchor can keep once the plan is turned a quarter: the
 * text would run along the wrong axis. A turned annotation is therefore
 * centred on the middle of where its text lies in the plan (width
 * estimated, `GLYPH_WIDTH_EM`) and drawn `text-anchor: middle` upright
 * there, so it keeps its place on the thing it annotates. The identity
 * keeps the origin-anchored text of an unturned plan.
 */
export function annotationFrame(
    origin: Point,
    text: string,
    fontSizeMm: number,
    orientation: Orientation,
): UprightFrame & { textAnchor: 'middle' | undefined } {
    if (isIdentityOrientation(orientation)) {
        return {
            x: origin.x,
            y: origin.y,
            transform: undefined,
            textAnchor: undefined,
        };
    }

    const lift = fontSizeMm * TEXT_MIDDLE_EM;
    const centre = {
        x: origin.x + (text.length * fontSizeMm * GLYPH_WIDTH_EM) / 2,
        y: origin.y - lift,
    };

    return {
        ...uprightFrame(centre, { x: 0, y: lift }, orientation),
        textAnchor: 'middle',
    };
}

/**
 * The sentence the live region speaks after the view is turned
 * (`SceneZoomControls.vue`): the angle the plan is drawn at, clockwise.
 * One function so the announcement and a future label never word it twice.
 */
export function orientationAnnouncement(orientation: Orientation): string {
    switch (orientation.quarterTurns) {
        case 1:
            return trans('View rotated by 90° clockwise');
        case 2:
            return trans('View rotated by 180°');
        case 3:
            return trans('View rotated by 90° counter-clockwise');
        default:
            return trans('View in plan orientation');
    }
}

/** `pxPerUnit` is screen pixels per viewBox millimetre at zoom 1. */
export function labelsVisible(
    zoom: number,
    pxPerUnit: number,
    fontMm: number = DEFAULT_LABEL_MM,
): boolean {
    return fontMm * pxPerUnit * zoom >= LABEL_MIN_PX;
}

export function placeLabel(element: {
    label: string | null;
    ref: string | null;
}): string {
    return element.label ?? element.ref ?? '';
}

export function containerLabel(
    element: { label: string | null; ref: string | null },
    fallback: string,
): string {
    return element.label ?? element.ref ?? fallback;
}

export function selectionAnnouncement(
    refs: string[],
    quantity: number,
): string {
    if (refs.length === 0) {
        return transChoice(
            '{1} No place selected. You can choose :count place.|[0,*] No place selected. You can choose :count places.',
            quantity,
        );
    }

    const list = refs.join(', ');

    return quantity === 1
        ? trans('Selected :list.', { list })
        : trans('Selected :list (:selected of :quantity).', {
              list,
              selected: String(refs.length),
              quantity: String(quantity),
          });
}

/**
 * The words the editor prints for the wire values of `ElementKind` and
 * `FixtureType` (ADR-0068): the raw values showed English to every
 * locale. Looked up when asked for, never at import time, because the
 * catalog is loaded after the modules are imported. An unknown value falls
 * through unchanged.
 */
export function elementKindLabel(kind: string): string {
    const labels: Record<string, string> = {
        zone: trans('Zone'),
        group: trans('Group'),
        place: trans('Place'),
        fixture: trans('Fixture'),
        annotation: trans('Annotation'),
        station: trans('Station'),
    };

    return labels[kind] ?? kind;
}

export function elementKindPluralLabel(kind: string): string {
    const labels: Record<string, string> = {
        zone: trans('Zones'),
        group: trans('Groups'),
        place: trans('Places'),
        fixture: trans('Fixtures'),
        annotation: trans('Annotations'),
        station: trans('Stations'),
    };

    return labels[kind] ?? kind;
}

export function fixtureTypeLabel(type: string): string {
    const labels: Record<string, string> = {
        table: trans('Table'),
        counter: trans('Counter'),
        stage: trans('Stage'),
        wall: trans('Wall'),
        pillar: trans('Pillar'),
        custom: trans('Custom'),
    };

    return labels[type] ?? type;
}

/** A category's `CapacityMode`: one row per place, or a counted pool. */
export function capacityModeLabel(mode: string): string {
    const labels: Record<string, string> = {
        unit: trans('Unit'),
        quantity: trans('Quantity'),
    };

    return labels[mode] ?? mode;
}
