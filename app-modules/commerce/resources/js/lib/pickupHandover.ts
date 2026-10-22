/**
 * The pickup console's handover arithmetic (F5d, D-COM-24, D-COM-33) — what
 * the panel offers, kept out of the component so it can be tested without a
 * page. The server stays the authority: `HandOverLines` refuses more units
 * than are left and a 16/18 line without the age confirmation whatever this
 * file says; the panel only never offers what it would refuse.
 */
export type PickupLine = Konventix.Commerce.Data.PickupLineData;

/** What the person at the counter has typed for one line, and the `left` it was typed against. */
export type QuantityEntry = { left: number; quantity: number };

export type Quantities = Record<string, QuantityEntry>;

/** A whole number from 0 to `left`; anything else (empty, NaN, negative) is 0, too much is all that is left. */
export function clampQuantity(value: unknown, left: number): number {
    const number = typeof value === 'number' ? value : Number(value);

    if (!Number.isFinite(number)) {
        return 0;
    }

    return Math.max(0, Math.min(Math.trunc(number), Math.max(0, left)));
}

/**
 * The quantities after the order changed under the panel (a refresh, another
 * counter handing over): a line keeps what was typed while its `left` is the
 * same; one whose `left` changed starts again at everything that is left —
 * the usual case at the counter is handing the lot over — and a line with
 * nothing left is 0.
 */
export function nextQuantities(
    previous: Quantities,
    lines: readonly PickupLine[],
): Quantities {
    const next: Quantities = {};

    for (const line of lines) {
        const kept = previous[line.orderLineId];

        next[line.orderLineId] =
            kept !== undefined && kept.left === line.leftQuantity
                ? kept
                : { left: line.leftQuantity, quantity: line.leftQuantity };
    }

    return next;
}

/** The units to hand over now, per line, zero lines left out — the request's `lines`. */
export function handOverLines(
    quantities: Quantities,
): { orderLineId: string; quantity: number }[] {
    return Object.entries(quantities)
        .filter(([, entry]) => entry.quantity > 0)
        .map(([orderLineId, entry]) => ({
            orderLineId,
            quantity: entry.quantity,
        }));
}

export function unitsChosen(quantities: Quantities): number {
    return Object.values(quantities).reduce(
        (sum, entry) => sum + entry.quantity,
        0,
    );
}

/**
 * The age the person collecting must be confirmed to have reached: the
 * highest mark among the lines being handed over now (D-COM-33) — a restricted
 * line left at 0 asks nobody for an ID. Null when none is restricted.
 */
export function requiredAge(
    lines: readonly PickupLine[],
    quantities: Quantities,
): number | null {
    let age: number | null = null;

    for (const line of lines) {
        if (
            line.minimumAge !== null &&
            (quantities[line.orderLineId]?.quantity ?? 0) > 0
        ) {
            age = Math.max(age ?? 0, line.minimumAge);
        }
    }

    return age;
}

/** The lines the packers still have to pack: units left and not prepared yet. */
export function unpackedLines(lines: readonly PickupLine[]): PickupLine[] {
    return lines.filter(
        (line) => line.status === 'paid' && line.leftQuantity > 0,
    );
}

/** Whether the filter's query differs from the console's defaults, so a link carries only what it must. */
export function consoleQuery(state: {
    status: string;
    search: string | null;
    order?: string | null;
    limit?: number;
}): Record<string, string | number> {
    const query: Record<string, string | number> = {};

    if (state.status !== 'open') {
        query.status = state.status;
    }

    if (state.search !== null && state.search.trim() !== '') {
        query.search = state.search.trim();
    }

    if (state.order) {
        query.order = state.order;
    }

    if (state.limit !== undefined && state.limit > 50) {
        query.limit = state.limit;
    }

    return query;
}
