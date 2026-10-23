import { Banknote, CreditCard, Landmark, ReceiptText } from '@lucide/vue';
import { describe, expect, it } from 'vitest';
import {
    choiceAfterRefusal,
    describedByIds,
    hasBillingErrors,
    initialChoice,
    paymentMethodIcon,
} from './paymentChoice';

/**
 * What the three pages that render step one's choice list decide on their
 * own (ADR-0091 point 3, D-COM-37): the radio that starts ticked, the icon
 * beside each word, and the ids a group is described by.
 */
const accounts = [{ id: 'a1' }, { id: 'a2' }, { id: 'a3' }];

describe('initialChoice', () => {
    it("ticks the server's default when the list holds it", () => {
        expect(initialChoice(accounts, 'a2')).toBe('a2');
    });

    it('ticks the first radio when the default is missing from the list', () => {
        expect(initialChoice(accounts, null)).toBe('a1');
        expect(initialChoice(accounts, 'gone')).toBe('a1');
    });

    it('ticks nothing in an empty list', () => {
        expect(initialChoice([], null)).toBeNull();
        expect(initialChoice([], 'a1')).toBeNull();
    });
});

describe('paymentMethodIcon', () => {
    it('gives each kind of method its own icon and cards the rest', () => {
        expect(paymentMethodIcon('bank_transfer')).toBe(Landmark);
        expect(paymentMethodIcon('on_site')).toBe(Banknote);
        expect(paymentMethodIcon('invoice')).toBe(ReceiptText);
        expect(paymentMethodIcon('stripe')).toBe(CreditCard);
        expect(paymentMethodIcon('mollie')).toBe(CreditCard);
        expect(paymentMethodIcon('null')).toBe(CreditCard);
    });
});

describe('describedByIds', () => {
    it('joins the ids that apply, in order', () => {
        expect(describedByIds('hold', false, 'status', null, undefined)).toBe(
            'hold status',
        );
    });

    it('is undefined, not an empty attribute, when none applies', () => {
        expect(describedByIds()).toBeUndefined();
        expect(describedByIds(false, null, undefined, '')).toBeUndefined();
    });
});

describe('a refused step one (#619)', () => {
    const accounts = [{ id: 'acc-stripe' }, { id: 'invoice' }];

    it('sees a refusal on any billing field, and only there', () => {
        expect(hasBillingErrors({ billingVatId: 'Too long.' })).toBe(true);
        expect(hasBillingErrors({ account: 'Choose one.' })).toBe(false);
        expect(hasBillingErrors({})).toBe(false);
    });

    it('ticks the invoice again after a billing refusal the total cannot explain', () => {
        expect(choiceAfterRefusal(accounts, 'acc-stripe', true, false)).toBe(
            'invoice',
        );
        // Above the ceiling the card needs the address too: the default stays.
        expect(choiceAfterRefusal(accounts, 'acc-stripe', true, true)).toBe(
            'acc-stripe',
        );
        expect(choiceAfterRefusal(accounts, 'acc-stripe', false, false)).toBe(
            'acc-stripe',
        );
        expect(
            choiceAfterRefusal(
                [{ id: 'acc-stripe' }],
                'acc-stripe',
                true,
                false,
            ),
        ).toBe('acc-stripe');
    });
});
