import { t } from './i18n';

/**
 * The pure half of the door's pickup mode (ADR-0087 point 6): what a scanned
 * or typed code is, what the person at the counter may choose, and what the
 * server's answers mean in words. Plain values in, plain values out — nothing
 * here touches IndexedDB, so nothing of an order can end up on the device.
 * The server stays the authority: it refuses whatever this file would not
 * offer.
 */
export type PickupView = Konventix.Platform.Fulfillment.PickupHandoverViewData;
export type PickupLine = Konventix.Platform.Fulfillment.PickupHandoverLineData;
export type PickupResult =
    Konventix.Platform.Fulfillment.PickupHandoverResultData;
export type PickupRefusal =
    Konventix.Platform.Fulfillment.PickupHandoverRefusal;

/** What a pickup QR starts with (`Commerce\Fulfillment\PickupCode::QR_PREFIX`). */
export const PICKUP_PREFIX = 'KVXP1.';

/** No 0/O, no 1/I/L (`PickupCode::ALPHABET`). */
const ALPHABET = /^[ABCDEFGHJKMNPQRSTUVWXYZ23456789]{8}$/;

/** Whitespace, every dash, the minus sign, soft hyphen, zero-width marks. */
const NOISE = /[\s\p{Z}\p{Pd}−­​-‍⁠﻿]+/gu;

const LEADING_SPACE = /^[\s\p{Z}​-‍⁠﻿]+/u;

/**
 * Whether a scanned string is a pickup QR rather than a ticket: the
 * `KVXP1.` prefix in any case, leading whitespace ignored — the server's
 * `PickupCode::isScan()`. A `KVX1.` ticket token never matches.
 */
export function isPickupScan(scanned: string): boolean {
    return scanned
        .replace(LEADING_SPACE, '')
        .toUpperCase()
        .startsWith(PICKUP_PREFIX);
}

/**
 * What to look up from the code field: a hardware scanner types its
 * `KVXP1.…` payload into the focused field, after whatever was already there,
 * so the last payload in it wins; typed text without one is taken as it is.
 */
export function codeToLookUp(fieldValue: string): string {
    const at = fieldValue.toUpperCase().lastIndexOf(PICKUP_PREFIX);

    return (at > 0 ? fieldValue.slice(at) : fieldValue).trim();
}

/**
 * Whether what was typed or scanned is a whole code worth asking the server
 * about: eight characters of the alphabet once prefix, spaces and dashes are
 * gone. The server normalises again; this only spares a request.
 */
export function isCompleteCode(typedOrScanned: string): boolean {
    let text = typedOrScanned.replace(NOISE, '').toUpperCase();

    if (text.startsWith(PICKUP_PREFIX)) {
        text = text.slice(PICKUP_PREFIX.length);
    }

    return ALPHABET.test(text);
}

/**
 * What the door does with a code that arrived from the camera or a hardware
 * scanner. A pickup QR is never a scan: at a pickup point it opens (or, with
 * the sheet up, feeds) the pickup mode; anywhere else it is refused on the
 * spot. Neither is ever buffered as a ticket scan.
 */
export function pickupScanAction(
    code: string,
    state: { handsOverPickups: boolean },
): 'not-pickup' | 'open' | 'refuse' {
    if (!isPickupScan(code)) {
        return 'not-pickup';
    }

    return state.handsOverPickups ? 'open' : 'refuse';
}

/** What the person at the counter has chosen for one line, and the `left` it was chosen against. */
export type QuantityEntry = { left: number; quantity: number };
export type Quantities = Record<string, QuantityEntry>;

/** A whole number from 0 to `left`; anything else is 0, too much is all that is left. */
export function clampQuantity(value: unknown, left: number): number {
    const number = typeof value === 'number' ? value : Number(value);

    if (!Number.isFinite(number)) {
        return 0;
    }

    return Math.max(0, Math.min(Math.trunc(number), Math.max(0, left)));
}

/**
 * The choice after the order changed under it (a handover, a refusal that
 * brought the current state): a line keeps what was chosen while its `left`
 * is the same; one whose `left` changed starts again at everything left — the
 * usual case is handing the lot over — and a line with nothing left is 0.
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

export function unitsChosen(quantities: Quantities): number {
    return Object.values(quantities).reduce(
        (sum, entry) => sum + entry.quantity,
        0,
    );
}

/**
 * The age to confirm: the highest mark among the lines going out now
 * (D-COM-33). A restricted line left at 0 asks nobody for an ID.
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

/**
 * The request's `lines`: the units going out now and, for each, the line's
 * handed-over count as this device sees it — what makes a resend safe.
 */
export function handOverLines(
    quantities: Quantities,
    lines: readonly PickupLine[],
): Array<{ order_line_id: string; quantity: number; handed_over: number }> {
    return lines
        .filter((line) => (quantities[line.orderLineId]?.quantity ?? 0) > 0)
        .map((line) => ({
            order_line_id: line.orderLineId,
            quantity: quantities[line.orderLineId].quantity,
            handed_over: line.handedOverQuantity,
        }));
}

/** One line's numbers as one sentence: ordered, gone, refunded, left. */
export function lineSummary(line: PickupLine): string {
    const parts = [
        t('Ordered: :count', { count: String(line.quantity) }),
        t('Handed over: :count', { count: String(line.handedOverQuantity) }),
    ];

    if (line.creditedQuantity > 0) {
        parts.push(
            t('Refunded: :count', { count: String(line.creditedQuantity) }),
        );
    }

    parts.push(t('Left: :count', { count: String(line.leftQuantity) }));

    return parts.join(' · ');
}

/** The ticket hint (D-COM-23): who bought, and whether their ticket is used. Never a gate. */
export function ticketHint(view: PickupView): string {
    if (view.ticketCheckedIn === null) {
        return t('No ticket is tied to this order.');
    }

    const name = view.buyerName ?? t('The ticket holder');

    return view.ticketCheckedIn
        ? t(':name holds the ticket and is checked in.', { name })
        : t(':name holds the ticket and is not checked in yet.', { name });
}

/**
 * A refusal in the door's own words; the server's message (in whatever
 * language the request ran in) only for a code this client does not know.
 */
export function refusalSentence(
    refusal: PickupRefusal | null,
    fallback: string | null,
): string {
    switch (refusal) {
        case 'age_not_confirmed':
            return t(
                'Confirm the age of the person collecting before handing over.',
            );
        case 'changed':
            return t(
                'This order changed in the meantime. Check what is left and hand over again.',
            );
        case 'too_many':
            return t(
                'More units were chosen than are left. Check what is left and hand over again.',
            );
        case 'already_handed_over':
            return t('This line has already been handed over.');
        case 'nothing_left':
            return t('Nothing of this line is left to hand over.');
        case 'no_lines':
            return t('Choose at least one line and how many to hand over.');
        case 'not_paid':
            return t(
                'This order is no longer paid. Send the guest to the info desk.',
            );
        case 'not_found':
            return t('No paid pickup order has this code at this event.');
        case 'unavailable':
            return t('Pre-ordered goods cannot be handed over here.');
        default:
            return fallback ?? t('Nothing was handed over.');
    }
}

/**
 * What a failed lookup or handover request tells the person at the counter.
 * 401 never gets here: it goes up as `deviceRejected`.
 */
export function pickupFailure(status: number | null): string {
    switch (status) {
        case 404:
            return t('No paid pickup order has this code at this event.');
        case 403:
            return t('This device is not at a pickup point.');
        case 503:
            return t('Pre-ordered goods cannot be handed over here.');
        case 422:
            return t('That is not a pickup code.');
        case 429:
            return t('Wait a moment and try again.');
        default:
            return t('That did not work. Check the connection and try again.');
    }
}
