import { trans } from 'laravel-vue-i18n';
import type { DraftDocument, PlanDocument, PlanElement } from './document';
import { rowMembers } from './rowOrder';

/**
 * The edits of rows (ADR-0090, D-RES-09) as pure functions over a draft: the
 * store applies them inside one labelled mutation, so each is one undo step.
 * A row is an entry of `seatRows`; its members are the places that name it
 * through `seatRowId`, so a place is in at most one row by construction and
 * "moving a place into a row" is one field.
 */

/** The longest label a row may have — the server's `SeatRowData::LABEL_MAX`. */
export const ROW_LABEL_MAX = 40;

/**
 * "Row 1", "Row 2", … — the first number whose label no row of the plan
 * carries yet, case ignored like the server's uniqueness. A catalog line, so
 * the German editor proposes "Reihe 1".
 */
export function nextRowLabel(document: PlanDocument): string {
    const taken = new Set(
        document.seatRows.map((row) => row.label.trim().toLowerCase()),
    );

    for (let number = 1; ; number++) {
        const label = trans('Row :number', { number: String(number) });

        if (!taken.has(label.toLowerCase())) {
            return label;
        }
    }
}

/** The places among `elements`, in the order given. */
export function placesOf(elements: readonly PlanElement[]): PlanElement[] {
    return elements.filter((element) => element.kind === 'place');
}

/**
 * Drops every row no place names any more. An empty row has nothing to
 * select, so nothing could ever fix it; it goes with its last place (undo
 * brings it back with the snapshot).
 */
export function pruneEmptyRows(draft: DraftDocument): void {
    const used = new Set(
        draft.elements
            .filter((element) => element.kind === 'place')
            .map((element) => element.seatRowId),
    );

    draft.seatRows = draft.seatRows.filter((row) => used.has(row.id));
}

/**
 * A new row from `placeIds` (the places among them only), labelled `label`.
 * Any of them already in a row leave it first — one field, so there is no
 * other way. The caller decides the id and the label.
 */
export function formRow(
    draft: DraftDocument,
    placeIds: readonly string[],
    rowId: string,
    label: string,
): void {
    const ids = new Set(placeIds);

    draft.seatRows.push({ id: rowId, label, groupsOnly: false });

    for (const element of draft.elements) {
        if (element.kind === 'place' && ids.has(element.id)) {
            element.seatRowId = rowId;
        }
    }
}

/** Puts the places among `placeIds` into `rowId`, or into no row (`null`). */
export function assignToRow(
    draft: DraftDocument,
    placeIds: readonly string[],
    rowId: string | null,
): void {
    const ids = new Set(placeIds);

    for (const element of draft.elements) {
        if (element.kind === 'place' && ids.has(element.id)) {
            element.seatRowId = rowId;
        }
    }
}

/** Removes the row entry and frees its places. */
export function dissolveRow(draft: DraftDocument, rowId: string): void {
    for (const element of draft.elements) {
        if (element.seatRowId === rowId) {
            element.seatRowId = null;
        }
    }

    draft.seatRows = draft.seatRows.filter((row) => row.id !== rowId);
}

/**
 * The row whose members are exactly `selection` — what the inspector shows
 * as "a row" rather than as a bunch of places. Needs at least two ids: one
 * selected place is a place, and its inspector names its row.
 */
export function selectedRowId(
    document: PlanDocument,
    selection: readonly string[],
): string | null {
    if (selection.length < 2) {
        return null;
    }

    const wanted = new Set(selection);

    for (const row of document.seatRows) {
        const members = rowMembers(document, row.id);

        if (
            members.length === wanted.size &&
            members.every((member) => wanted.has(member.id))
        ) {
            return row.id;
        }
    }

    return null;
}
