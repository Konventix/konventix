import { trans } from 'laravel-vue-i18n';

/**
 * The words commerce prints for its enum values (ADR-0068). The raw enum values
 * (`payment_reversed`, `succeeded`) are wire values, not text: a page that
 * printed them showed English to every locale. Each label is looked up when
 * it is asked for, never at import time, because the catalog is loaded
 * after the modules are imported.
 *
 * An unknown value falls through unchanged — a status added on the server
 * shows up raw rather than as an empty badge.
 */
export function orderStatusLabel(status: string): string {
    const labels: Record<string, string> = {
        pending: trans('Pending'),
        paid: trans('Paid'),
        cancelled: trans('Cancelled'),
        refunded: trans('Refunded'),
        // Not a variant of "paid": was paid, and is owed again (ADR-0057
        // point 3).
        payment_reversed: trans('Payment reversed'),
        // Never an order, only a payer on a payment page (D-CHK-01).
        abandoned: trans('Checkout abandoned'),
    };

    return labels[status] ?? status;
}

export function paymentStatusLabel(status: string): string {
    const labels: Record<string, string> = {
        pending: trans('Pending'),
        succeeded: trans('Succeeded'),
        failed: trans('Failed'),
        expired: trans('Expired'),
        reversed: trans('Reversed'),
        // A newer attempt for the same order replaced it (D-CHK-02).
        superseded: trans('Superseded'),
    };

    return labels[status] ?? status;
}

export function reversalStatusLabel(status: string): string {
    const labels: Record<string, string> = {
        open: trans('Open'),
        final: trans('Final'),
        withdrawn: trans('Withdrawn'),
    };

    return labels[status] ?? status;
}

/** What an order settles: one registration, or a whole cart (ADR-0047). */
export function settlesTypeLabel(type: string): string {
    const labels: Record<string, string> = {
        registration: trans('Registration'),
        cart: trans('Cart'),
    };

    return labels[type] ?? type;
}

/**
 * The system an order copied in by hand was paid in (#295, the order's
 * `legacy_source`). A product name, the same in every language, so no
 * catalog entry.
 */
export function legacySourceLabel(source: string | null): string {
    const labels: Record<string, string> = {
        eventula: 'Eventula',
    };

    // A legacy order always names its system; null is only the generated type's width.
    return source === null ? '' : (labels[source] ?? source);
}

/** A product's VAT rate class (`TaxClass`). */
export function taxClassLabel(taxClass: string): string {
    const labels: Record<string, string> = {
        standard: trans('Standard rate'),
        reduced: trans('Reduced rate'),
    };

    return labels[taxClass] ?? taxClass;
}

/** Which of the two amounts a product's price shows (`PriceDisplay`). */
export function priceDisplayLabel(priceDisplay: string): string {
    const labels: Record<string, string> = {
        gross: trans('gross'),
        net: trans('net'),
    };

    return labels[priceDisplay] ?? priceDisplay;
}

/**
 * The youth-protection mark of a product (`AgeRestriction`, D-COM-33), in
 * words — what a screen reader hears and a select offers. The visible mark
 * is the short "16+" of `AgeRestrictionBadge`.
 */
export function ageRestrictionLabel(restriction: string): string {
    const labels: Record<string, string> = {
        none: trans('No age restriction'),
        '16': trans('From 16 years'),
        '18': trans('From 18 years'),
    };

    return labels[restriction] ?? restriction;
}

/**
 * How a product's goods reach the buyer (`FulfillmentType`, F5b, D-COM-21) —
 * the same words the server's `FulfillmentType::label()` prints in mails and
 * refusals.
 */
export function fulfillmentTypeLabel(type: string): string {
    const labels: Record<string, string> = {
        none: trans('Nothing to collect'),
        pickup_at_event: trans('Pickup at the event'),
        pickup: trans('Pickup at the organiser'),
        shipping: trans('Shipping'),
    };

    return labels[type] ?? type;
}

/**
 * Where a goods line of a pickup order stands (`FulfillmentStatus`, F5c,
 * D-COM-24) — the same words the server's `FulfillmentStatus::label()` prints.
 */
export function fulfillmentStatusLabel(status: string): string {
    const labels: Record<string, string> = {
        paid: trans('Paid'),
        prepared: trans('Prepared'),
        handed_over: trans('Handed over'),
    };

    return labels[status] ?? status;
}

/**
 * Where a whole pickup order stands (`PickupProgress`, F5d) — the same words
 * the server's `PickupProgress::label()` prints. `paid` reads "Paid" because it
 * is the order-level counterpart of the line status of the same name: paid and
 * not packed yet.
 */
export function pickupProgressLabel(progress: string): string {
    const labels: Record<string, string> = {
        paid: trans('Paid'),
        prepared: trans('Prepared'),
        partial: trans('Partly handed over'),
        done: trans('Done'),
    };

    return labels[progress] ?? progress;
}

/** The status filter of the pickup console (`PickupListFilter`, F5d). */
export function pickupFilterLabel(filter: string): string {
    const labels: Record<string, string> = {
        open: trans('Open'),
        paid: trans('Paid'),
        prepared: trans('Prepared'),
        partial: trans('Partly handed over'),
        done: trans('Done'),
        all: trans('All'),
    };

    return labels[filter] ?? pickupProgressLabel(filter);
}

/** The short tax note beside an order total. */
export function taxTreatmentLabel(treatment: string): string {
    const labels: Record<string, string> = {
        standard: trans('VAT'),
        reverse_charge: trans('Reverse charge'),
        // A statute reference, the same in every language.
        small_business: '§ 19 UStG',
    };

    return labels[treatment] ?? treatment;
}

/**
 * Why the operator refunded (ADR-0048) — the codes are the server's
 * `RefundReason`, and it rejects anything else, so the dialog offers
 * exactly these.
 */
export function refundReasonLabels(): Record<
    Konventix.Commerce.Enums.RefundReason,
    string
> {
    return {
        'customer-request': trans('The customer asked for it'),
        'event-cancelled': trans('The event was cancelled'),
        'duplicate-payment': trans('Paid twice'),
        goodwill: trans('Goodwill'),
    };
}

export function refundReasonLabel(reason: string | null): string {
    // A credit note always carries its reason; null is only the generated type's width.
    return reason === null
        ? ''
        : ((refundReasonLabels() as Record<string, string>)[reason] ?? reason);
}

export function couponStatusLabel(status: string): string {
    const labels: Record<string, string> = {
        active: trans('Active'),
        scheduled: trans('Not yet valid'),
        expired: trans('Expired'),
        switched_off: trans('Switched off'),
        archived: trans('Archived'),
    };

    return labels[status] ?? status;
}

export function couponKindLabel(kind: string): string {
    const labels: Record<string, string> = {
        percent: trans('Percent off'),
        amount_per_unit: trans('Amount off each'),
        amount_per_order: trans('Amount off the order'),
        target_price: trans('Fixed price each'),
    };

    return labels[kind] ?? kind;
}

export function couponTargetKindLabel(kind: string): string {
    const labels: Record<string, string> = {
        event: trans('Event'),
        registration_type: trans('Registration type'),
        product: trans('Product'),
        product_variant: trans('Product variant'),
    };

    return labels[kind] ?? kind;
}

export function couponAudienceRuleLabel(rule: string): string {
    const labels: Record<string, string> = {
        event_audience: trans('Belongs to the event'),
        event_attended: trans('Was checked in at the event'),
    };

    return labels[rule] ?? rule;
}

export function couponRedemptionStateLabel(state: string): string {
    const labels: Record<string, string> = {
        reserved: trans('Reserved'),
        spent: trans('Used'),
        released: trans('Given back'),
    };

    return labels[state] ?? state;
}

/** A personal coupon code's own state on "My coupons" (#440), not its coupon's. */
export function myCouponCodeStatusLabel(status: string): string {
    const labels: Record<string, string> = {
        usable: trans('Usable'),
        upcoming: trans('Upcoming'),
        used: trans('Used'),
        switched_off: trans('Switched off'),
        expired: trans('Expired'),
    };

    return labels[status] ?? status;
}

/**
 * How booked money reached the operator (#359) — `PaymentMethod`'s wire
 * values. The enum is inbound only (the booking dialog posts it), so no
 * generated type carries it; the server validates the value.
 */
export type PaymentMethod =
    'bank_transfer' | 'cash' | 'card_terminal' | 'other';

export function paymentMethodLabels(): Record<PaymentMethod, string> {
    return {
        bank_transfer: trans('Bank transfer'),
        cash: trans('Cash'),
        card_terminal: trans('Card terminal (SumUp)'),
        other: trans('Other'),
    };
}
