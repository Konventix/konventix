import { describe, expect, it } from 'vitest';
import {
    allowsInvoice,
    defaultOptions,
    derivedSettlement,
    isUnconnectedAccount,
    keptDefault,
    settlementAxisOf,
    settlementForAxis,
    toggleMethod,
} from './paymentMethods';
import type { PaymentMethodOption } from './paymentMethods';

/**
 * The type editor's payment rules (ADR-0091 points 1 and 2): the axis reads
 * free / paid / external, "paid" goes out as `instant`, and the server
 * derives `invoice` from a list of exactly `[invoice]`.
 */
const catalogue: PaymentMethodOption[] = [
    { key: 'stripe', label: 'Stripe', connected: true },
    { key: 'mollie', label: 'Mollie', connected: false },
    { key: 'unzer', label: 'Unzer', connected: false },
    { key: 'bank_transfer', label: 'Bank transfer', connected: true },
    { key: 'on_site', label: 'On site', connected: false },
    { key: 'invoice', label: 'Invoice', connected: false },
];

describe('the settlement axis', () => {
    it('puts instant and invoice on "paid" and keeps free and external', () => {
        expect(settlementAxisOf('instant')).toBe('paid');
        expect(settlementAxisOf('invoice')).toBe('paid');
        expect(settlementAxisOf('free')).toBe('free');
        expect(settlementAxisOf('external')).toBe('external');
    });

    it('sends "paid" as instant, so an emptied list is never read as invoice only', () => {
        expect(settlementForAxis('paid')).toBe('instant');
        expect(settlementForAxis('free')).toBe('free');
        expect(settlementForAxis('external')).toBe('external');
        expect(settlementForAxis(settlementAxisOf('invoice'))).toBe('instant');
    });

    it('derives invoice from exactly [invoice] and instant from every other paid list', () => {
        expect(derivedSettlement('paid', ['invoice'])).toBe('invoice');
        expect(derivedSettlement('paid', ['stripe', 'invoice'])).toBe(
            'instant',
        );
        expect(derivedSettlement('paid', [])).toBe('instant');
        expect(derivedSettlement('free', ['invoice'])).toBe('free');
        expect(derivedSettlement('external', [])).toBe('external');
    });
});

describe('the method picker', () => {
    it('keeps the list in the catalogue order, invoice last, whatever the order of the ticks', () => {
        let methods: string[] = [];

        methods = toggleMethod(methods, 'invoice', true, catalogue);
        methods = toggleMethod(methods, 'on_site', true, catalogue);
        methods = toggleMethod(methods, 'stripe', true, catalogue);

        expect(methods).toEqual(['stripe', 'on_site', 'invoice']);
        expect(toggleMethod(methods, 'on_site', false, catalogue)).toEqual([
            'stripe',
            'invoice',
        ]);
        // Ticking twice adds nothing.
        expect(toggleMethod(methods, 'stripe', true, catalogue)).toEqual(
            methods,
        );
    });

    it('asks for the payment terms only while invoice is ticked', () => {
        expect(allowsInvoice(['stripe', 'invoice'])).toBe(true);
        expect(allowsInvoice(['stripe'])).toBe(false);
        expect(allowsInvoice([])).toBe(false);
    });

    it('marks an account the brand has not connected, never invoice', () => {
        expect(isUnconnectedAccount(catalogue[1])).toBe(true);
        expect(isUnconnectedAccount(catalogue[0])).toBe(false);
        expect(isUnconnectedAccount(catalogue[5])).toBe(false);
    });
});

describe('the default', () => {
    it('offers the ticked methods, or every account but never invoice when nothing is ticked', () => {
        expect(
            defaultOptions(['bank_transfer', 'invoice'], catalogue).map(
                (option) => option.key,
            ),
        ).toEqual(['bank_transfer', 'invoice']);
        expect(
            defaultOptions([], catalogue).map((option) => option.key),
        ).toEqual(['stripe', 'mollie', 'unzer', 'bank_transfer', 'on_site']);
    });

    it('drops a default the ticks no longer allow and keeps one they still do', () => {
        expect(keptDefault('stripe', ['bank_transfer'], catalogue)).toBeNull();
        expect(keptDefault('invoice', [], catalogue)).toBeNull();
        expect(keptDefault('mollie', [], catalogue)).toBe('mollie');
        expect(keptDefault('invoice', ['stripe', 'invoice'], catalogue)).toBe(
            'invoice',
        );
        expect(keptDefault(null, ['stripe'], catalogue)).toBeNull();
    });
});
