/**
 * The type editor's settlement axis and payment-method picker (ADR-0091
 * points 1 and 2, D-REG-32).
 *
 * The axis reads free / paid / external. "Paid" carries the list of payment
 * methods, and the browser sends it as `instant`: the server derives the
 * stored settlement from the list (`RegistrationTypeData::storedSettlement()`
 * — exactly `[invoice]` is an invoice type, every other paid list `instant`).
 * Sending `invoice` would not do: an emptied list under `invoice` means
 * "invoice only" there, which is how callers that send no list keep working.
 *
 * Plain functions so the rules are provable without a DOM; the card renders
 * them.
 */
export type SettlementAxis = 'free' | 'paid' | 'external';

export type PaymentMethodOption =
    Konventix.Platform.Data.PaymentMethodOptionData;

/** The key that is a route of the order rather than an account. */
export const INVOICE = 'invoice';

/** Where a stored settlement sits on the editor's axis. */
export function settlementAxisOf(settlement: string): SettlementAxis {
    if (settlement === 'free' || settlement === 'external') {
        return settlement;
    }

    return 'paid';
}

/** What the browser sends for a point on the axis. */
export function settlementForAxis(axis: SettlementAxis): string {
    return axis === 'paid' ? 'instant' : axis;
}

/**
 * The settlement the server will store: what the editor shows as the
 * consequence of the ticks.
 */
export function derivedSettlement(
    axis: SettlementAxis,
    methods: readonly string[],
): string {
    if (axis !== 'paid') {
        return axis;
    }

    return methods.length === 1 && methods[0] === INVOICE
        ? 'invoice'
        : 'instant';
}

/** Whether invoice is enabled — the payment terms only matter then. */
export function allowsInvoice(methods: readonly string[]): boolean {
    return methods.includes(INVOICE);
}

/**
 * The list with `key` ticked or unticked, kept in the catalogue's order
 * (the connectable providers, invoice last), so a save never reorders it.
 */
export function toggleMethod(
    methods: readonly string[],
    key: string,
    checked: boolean,
    catalogue: readonly PaymentMethodOption[],
): string[] {
    const next = new Set(methods);

    if (checked) {
        next.add(key);
    } else {
        next.delete(key);
    }

    return catalogue
        .map((option) => option.key)
        .filter((candidate) => next.has(candidate));
}

/**
 * What the default may be: one of the ticked methods, or — with nothing
 * ticked, which allows every account the brand offers — one of the
 * accounts, never invoice.
 */
export function defaultOptions(
    methods: readonly string[],
    catalogue: readonly PaymentMethodOption[],
): PaymentMethodOption[] {
    return methods.length === 0
        ? catalogue.filter((option) => option.key !== INVOICE)
        : catalogue.filter((option) => methods.includes(option.key));
}

/** The default, dropped when the ticks no longer allow it. */
export function keptDefault(
    current: string | null,
    methods: readonly string[],
    catalogue: readonly PaymentMethodOption[],
): string | null {
    if (current === null) {
        return null;
    }

    return defaultOptions(methods, catalogue).some(
        (option) => option.key === current,
    )
        ? current
        : null;
}

/**
 * Whether to mark a method "not connected": an account the brand does not
 * offer right now. Invoice is no account and is never marked.
 */
export function isUnconnectedAccount(option: PaymentMethodOption): boolean {
    return option.key !== INVOICE && !option.connected;
}
