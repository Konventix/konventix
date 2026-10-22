import type { PlanDocument, PlanElement } from './document';

/**
 * The natural order of the places of a row (ADR-0090, design §4.2) — the
 * client mirror of `Plans\SeatRowProjector::compare()`, rule for rule. The
 * server stores each place's `seat_row_position` from it; the editor shows
 * the same position before anything is saved. Change one and you change both
 * (`SeatRowProjectorTest` and `rowOrder.test.ts` pin the same sample).
 *
 * A place's key is its ref, falling back to its label, then its id. Two keys
 * compare by the text before the trailing digit run, then by the run as a
 * number of any length (a key without a run first), then by the whole key,
 * then by id — so `A-2` comes before `A-10` and `A-03` before `A-3`. Strings
 * compare by code unit, never by locale: a save and a screen agree on any
 * browser.
 */
function keyOf(element: PlanElement): string {
    return element.ref ?? element.label ?? element.id;
}

function split(key: string): [string, string | null] {
    const match = /^([\s\S]*?)([0-9]+)$/.exec(key);

    return match ? [match[1], match[2]] : [key, null];
}

function compareText(a: string, b: string): number {
    return a < b ? -1 : a > b ? 1 : 0;
}

function compareDigits(a: string | null, b: string | null): number {
    if (a === null || b === null) {
        return (a === null ? 0 : 1) - (b === null ? 0 : 1);
    }

    const left = a.replace(/^0+/, '');
    const right = b.replace(/^0+/, '');

    return left.length - right.length || compareText(left, right);
}

export function compareRowPlaces(a: PlanElement, b: PlanElement): number {
    const [prefixA, digitsA] = split(keyOf(a));
    const [prefixB, digitsB] = split(keyOf(b));

    return (
        compareText(prefixA, prefixB) ||
        compareDigits(digitsA, digitsB) ||
        compareText(keyOf(a), keyOf(b)) ||
        compareText(a.id, b.id)
    );
}

/** The places that name `rowId`, in position order. */
export function rowMembers(
    document: PlanDocument,
    rowId: string,
): PlanElement[] {
    return document.elements
        .filter(
            (element) =>
                element.kind === 'place' && element.seatRowId === rowId,
        )
        .sort(compareRowPlaces);
}

export type RowPosition = { rowId: string; position: number; count: number };

/**
 * Where every place of a row sits: place id → its row, 1-based position and
 * the row's size. A place in no row, or naming a row the document does not
 * have, is absent — the same total reading the projector has.
 */
export function rowPositions(document: PlanDocument): Map<string, RowPosition> {
    const known = new Set(document.seatRows.map((row) => row.id));
    const members = new Map<string, PlanElement[]>();

    for (const element of document.elements) {
        if (
            element.kind === 'place' &&
            element.seatRowId !== null &&
            known.has(element.seatRowId)
        ) {
            const list = members.get(element.seatRowId) ?? [];
            list.push(element);
            members.set(element.seatRowId, list);
        }
    }

    const positions = new Map<string, RowPosition>();

    for (const [rowId, list] of members) {
        list.sort(compareRowPlaces).forEach((element, index) => {
            positions.set(element.id, {
                rowId,
                position: index + 1,
                count: list.length,
            });
        });
    }

    return positions;
}
