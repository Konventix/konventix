<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Event;
use Konventix\Commerce\Actions\RecordPaymentSuccess;
use Konventix\Commerce\Enums\PaymentMethod;
use Konventix\Commerce\Events\PaymentReceived;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Models\Payment;

it('labels every payment method in English and German', function (): void {
    expect(PaymentMethod::BankTransfer->label())->toBe('Bank transfer')
        ->and(PaymentMethod::Cash->label())->toBe('Cash')
        ->and(PaymentMethod::CardTerminal->label())->toBe('Card terminal (SumUp)')
        ->and(PaymentMethod::Other->label())->toBe('Other');

    app()->setLocale('de');

    expect(PaymentMethod::BankTransfer->label())->toBe('Überweisung')
        ->and(PaymentMethod::Cash->label())->toBe('Bar')
        ->and(PaymentMethod::CardTerminal->label())->toBe('Kartenterminal (SumUp)')
        ->and(PaymentMethod::Other->label())->toBe('Sonstige');
});

it('keeps the stored values short and stable', function (): void {
    expect(collect(PaymentMethod::cases())->map->value->all())
        ->toBe(['bank_transfer', 'cash', 'card_terminal', 'other']);
});

it('round-trips the booking columns on a payment', function (): void {
    $this->withBrand();
    $payment = Payment::factory()->succeeded()->create([
        'method' => PaymentMethod::CardTerminal,
        'reference' => 'SUMUP-12345',
        'note' => 'Paid at the desk',
        'booked_by_user_id' => '01J0000000000000000000000A',
    ])->refresh();

    expect($payment->method)->toBe(PaymentMethod::CardTerminal)
        ->and($payment->reference)->toBe('SUMUP-12345')
        ->and($payment->note)->toBe('Paid at the desk')
        ->and($payment->booked_by_user_id)->toBe('01J0000000000000000000000A');
});

it('leaves the booking columns null on a PSP payment', function (): void {
    $this->withBrand();
    $payment = Payment::factory()->create()->refresh();

    expect($payment->method)->toBeNull()
        ->and($payment->reference)->toBeNull()
        ->and($payment->note)->toBeNull()
        ->and($payment->booked_by_user_id)->toBeNull();
});

it('lets PaymentReceived carry the method of the payment, and null without one', function (): void {
    $this->withBrand();
    $order = Order::factory()->create(['total_gross' => '119.00', 'currency' => 'EUR']);
    $booked = Payment::factory()->create(['order_id' => $order->id, 'amount' => '119.00', 'method' => PaymentMethod::Cash]);
    $psp = Payment::factory()->create(['order_id' => $order->id, 'amount' => '119.00']);

    Event::fake([PaymentReceived::class]);

    app(RecordPaymentSuccess::class)->handle($booked);
    app(RecordPaymentSuccess::class)->handle($psp);

    Event::assertDispatched(PaymentReceived::class, fn (PaymentReceived $e): bool => $e->paymentId === $booked->id && $e->paymentMethod === 'cash');
    Event::assertDispatched(PaymentReceived::class, fn (PaymentReceived $e): bool => $e->paymentId === $psp->id && $e->paymentMethod === null);
});
