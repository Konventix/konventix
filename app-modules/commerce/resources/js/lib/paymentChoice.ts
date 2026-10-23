import { Banknote, CreditCard, Landmark, ReceiptText } from '@lucide/vue';
import type { Component } from 'vue';

/**
 * Step one of the checkout is one choice list with the default ticked
 * (ADR-0091 point 3, D-COM-37). What the page decides on its own is small and
 * lives here so the three pages that render the list share it and a test can
 * pin it: which radio starts ticked, the icon beside each word, and how the
 * ids a group is described by are joined.
 */
type Choosable = { id: string };

/**
 * The radio that starts ticked: the server's default when the list still
 * holds it, else the first one — a list the page was handed always has a
 * ticked radio, so Continue never posts nothing. Null only for an empty list.
 */
export function initialChoice(
    accounts: readonly Choosable[],
    defaultChoice: string | null,
): string | null {
    if (
        defaultChoice !== null &&
        accounts.some((account) => account.id === defaultChoice)
    ) {
        return defaultChoice;
    }

    return accounts[0]?.id ?? null;
}

/**
 * The icon beside a method's word. The word is always there too: neither
 * the icon nor the colour of a ticked row is the only thing that tells one
 * method from another (WCAG 1.4.1).
 */
export function paymentMethodIcon(provider: string): Component {
    switch (provider) {
        case 'bank_transfer':
            return Landmark;
        case 'on_site':
            return Banknote;
        case 'invoice':
            return ReceiptText;
        default:
            return CreditCard;
    }
}

/**
 * The ids an element is described by, joined for `aria-describedby`: the ones
 * that apply right now, `undefined` — not an empty attribute that points at
 * nothing — when none does.
 */
export function describedByIds(
    ...ids: ReadonlyArray<string | false | null | undefined>
): string | undefined {
    const present = ids.filter(
        (id): id is string => typeof id === 'string' && id !== '',
    );

    return present.length > 0 ? present.join(' ') : undefined;
}

/**
 * The billing fields step one may post (#4, #619) — the names
 * `CartBillingFields` binds its errors to.
 */
export const BILLING_FIELDS = [
    'billingOrganizationName',
    'billingAddressLine',
    'billingPostalCode',
    'billingCity',
    'billingCountryCode',
    'billingVatId',
] as const;

/**
 * Whether the page carries a refusal for one of the billing fields. The
 * fields then render whatever else the page would decide — a refused field
 * nobody can see is no form error (ADR-0055) — on the server render too.
 */
export function hasBillingErrors(
    errors: Readonly<Record<string, string | undefined>>,
): boolean {
    return BILLING_FIELDS.some((field) => Boolean(errors[field]));
}

/**
 * The method a refused step one starts on again (#619). A billing refusal on
 * a page whose total asks for no address can only have come from the
 * invoice, so the invoice is ticked again where it is offered and its
 * fields show their errors; otherwise the server's default.
 */
export function choiceAfterRefusal(
    accounts: readonly Choosable[],
    defaultChoice: string | null,
    billingRefused: boolean,
    addressRequired: boolean,
): string | null {
    if (
        billingRefused &&
        !addressRequired &&
        accounts.some((account) => account.id === 'invoice')
    ) {
        return 'invoice';
    }

    return defaultChoice;
}
