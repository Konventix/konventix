<?php

declare(strict_types=1);

use Konventix\Commerce\Models\CartLine;
use Konventix\Commerce\Models\CommerceBrandSettings;
use Konventix\Commerce\Models\OrderLine;
use Konventix\Commerce\Models\SettlementAccount;
use Konventix\Commerce\Settlement\DefaultPaymentMethod;

/**
 * Which payment method step one ticks in advance (ADR-0091 point 3, D-COM-37,
 * design §4): the type default the lines agree on among what is offered
 * (lines without one are neutral, operator 2026-10-23), else the
 * brand's default if it is offered, else the first offered in
 * `CONNECTABLE` order with invoice last. The rule takes the offer it is
 * handed and never widens it.
 *
 * Helper names prefixed `defaultMethod*` — Pest helpers are process-global
 * (.ai/rules/tests.md).
 */
function defaultMethodResolver(): DefaultPaymentMethod
{
    return app(DefaultPaymentMethod::class);
}

it('ticks the type default every line shares, when it is offered', function (): void {
    expect(defaultMethodResolver()->resolve(['stripe', 'bank_transfer'], ['bank_transfer'], 'stripe'))->toBe('bank_transfer')
        ->and(defaultMethodResolver()->resolve(['stripe', 'bank_transfer'], ['bank_transfer', 'bank_transfer'], null))->toBe('bank_transfer');
});

it('falls back to the brand default when the type default is not offered', function (): void {
    expect(defaultMethodResolver()->resolve(['stripe', 'bank_transfer'], ['mollie'], 'bank_transfer'))->toBe('bank_transfer');
});

it('treats a line without a default as neutral, so the other line\'s default is ticked', function (): void {
    // A ticket that wants a transfer and a T-shirt that wants nothing in
    // particular: the offer already holds only what both allow, so the
    // ticket's default is the one to tick (operator, 2026-10-23).
    expect(defaultMethodResolver()->resolve(['stripe', 'bank_transfer'], ['bank_transfer', null], 'stripe'))->toBe('bank_transfer')
        ->and(defaultMethodResolver()->resolve(['stripe', 'bank_transfer'], [null, 'bank_transfer', null], 'stripe'))->toBe('bank_transfer')
        // Nobody with an opinion: the brand's default, as before.
        ->and(defaultMethodResolver()->resolve(['stripe', 'bank_transfer'], [null], 'bank_transfer'))->toBe('bank_transfer');
});

it('ticks the offered default most lines name when the lines disagree', function (): void {
    expect(defaultMethodResolver()->resolve(['stripe', 'bank_transfer'], ['bank_transfer', 'stripe', 'bank_transfer'], null))->toBe('bank_transfer');
});

it('breaks a tie with the brand default when it is among the tied, else with offer order', function (): void {
    $resolver = defaultMethodResolver();

    expect($resolver->resolve(['stripe', 'bank_transfer'], ['stripe', 'bank_transfer'], 'bank_transfer'))->toBe('bank_transfer')
        ->and($resolver->resolve(['stripe', 'bank_transfer', 'on_site'], ['bank_transfer', 'stripe'], 'on_site'))->toBe('stripe')
        // The order of the lines does not decide it.
        ->and($resolver->resolve(['stripe', 'bank_transfer'], ['bank_transfer', 'stripe'], null))->toBe('stripe');
});

it('ignores a line default that is not on offer', function (): void {
    // The ticket wants Mollie, which the T-shirt does not allow; the offer
    // shows only what both allow, so Mollie is no opinion and the other
    // line's offered default decides.
    expect(defaultMethodResolver()->resolve(['stripe', 'bank_transfer'], ['mollie', 'bank_transfer'], 'stripe'))->toBe('bank_transfer');
});

it('ticks the first offered in connectable order when nobody has an opinion, whatever order the offer came in', function (): void {
    $resolver = defaultMethodResolver();

    expect($resolver->resolve(['on_site', 'bank_transfer', 'mollie'], [null], null))->toBe('mollie')
        ->and($resolver->resolve(['on_site', 'bank_transfer'], [], null))->toBe('bank_transfer')
        // A brand default that is not offered is no opinion either.
        ->and($resolver->resolve(['on_site', 'unzer'], ['stripe'], 'mollie'))->toBe('unzer');
});

it('puts invoice last, and keys outside the vocabulary after the known ones', function (): void {
    $resolver = defaultMethodResolver();

    expect($resolver->resolve(['invoice', 'on_site'], [null], null))->toBe('on_site')
        ->and($resolver->resolve(['invoice'], [null], null))->toBe('invoice')
        // The `null` provider of a demo brand (LocalHostedCheckoutAdapter).
        ->and($resolver->resolve(['null', 'bank_transfer'], [null], null))->toBe('bank_transfer');
});

it('ticks the type default invoice only when invoice is offered', function (): void {
    expect(defaultMethodResolver()->resolve(['stripe', 'invoice'], ['invoice'], 'stripe'))->toBe('invoice')
        ->and(defaultMethodResolver()->resolve(['stripe'], ['invoice'], 'stripe'))->toBe('stripe');
});

it('ticks nothing when nothing is offered', function (): void {
    expect(defaultMethodResolver()->resolve([], ['stripe'], 'stripe'))->toBeNull();
});

it('puts the offered accounts in the order the choice list reads them', function (): void {
    $accounts = collect([
        new SettlementAccount(['provider' => 'on_site']),
        new SettlementAccount(['provider' => 'null']),
        new SettlementAccount(['provider' => 'stripe']),
        new SettlementAccount(['provider' => 'bank_transfer']),
    ]);

    expect(defaultMethodResolver()->orderedAccounts($accounts)->map(fn (SettlementAccount $account): string => $account->provider)->all())
        ->toBe(['stripe', 'bank_transfer', 'on_site', 'null']);
});

it('answers with the offered account, reading the brand default and the lines', function (): void {
    $brand = $this->withBrand();
    $stripe = SettlementAccount::factory()->provider(SettlementAccount::PROVIDER_STRIPE)->create();
    $transfer = SettlementAccount::factory()->bankTransfer()->create();
    $accounts = collect([$stripe, $transfer]);

    CommerceBrandSettings::factory()->create(['default_payment_method' => 'bank_transfer']);

    $resolver = defaultMethodResolver();
    $bare = [new CartLine, new OrderLine];

    // Nobody on the lines has an opinion: the brand's.
    expect($resolver->accountFor($brand->id, $bare, $accounts)?->id)->toBe($transfer->id);

    // A type default wins over the brand's.
    $typed = new CartLine(['default_payment_method' => 'stripe']);

    expect($resolver->accountFor($brand->id, [$typed], $accounts)?->id)->toBe($stripe->id);

    // Nothing offered, nothing ticked.
    expect($resolver->accountFor($brand->id, [$typed], collect()))->toBeNull();
});

it('lets a brand without a settings row fall through to the first offered', function (): void {
    $brand = $this->withBrand();
    $mollie = SettlementAccount::factory()->provider(SettlementAccount::PROVIDER_MOLLIE)->create();
    $transfer = SettlementAccount::factory()->bankTransfer()->create();

    expect(defaultMethodResolver()->accountFor($brand->id, [new CartLine], collect([$transfer, $mollie]))?->id)->toBe($mollie->id);
});

it('reads the local stand-in account as every hosted provider, as the lines\' lists do', function (): void {
    $brand = $this->withBrand();
    $local = SettlementAccount::factory()->provider(SettlementAccount::PROVIDER_NULL)->create();
    $transfer = SettlementAccount::factory()->bankTransfer()->create();
    $accounts = collect([$transfer, $local]);

    // A type default of `stripe` is met by the demo brand's `null` account.
    expect(defaultMethodResolver()->accountFor($brand->id, [new CartLine(['default_payment_method' => 'stripe'])], $accounts)?->id)->toBe($local->id);

    // With nobody having an opinion the first in connectable order is a
    // hosted one, and the stand-in is it.
    expect(defaultMethodResolver()->accountFor($brand->id, [new CartLine], $accounts)?->id)->toBe($local->id);
});
