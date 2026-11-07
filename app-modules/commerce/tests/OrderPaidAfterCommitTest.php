<?php

declare(strict_types=1);

use Carbon\Carbon;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Konventix\Commerce\Actions\RecordPaymentSuccess;
use Konventix\Commerce\Documents\InvoiceWithholding;
use Konventix\Commerce\Enums\OrderStatus;
use Konventix\Commerce\Enums\PaymentStatus;
use Konventix\Commerce\Listeners\IssueInvoiceOnOrderPaid;
use Konventix\Commerce\Listeners\NotifyOperatorsOnPaymentUnapplied;
use Konventix\Commerce\Listeners\SendPaymentReceivedMailOnOrderPaid;
use Konventix\Commerce\Listeners\SendPickupCodeMailOnOrderPaid;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Models\Payment;
use Konventix\Commerce\Models\SettlementAccount;
use Konventix\Messaging\Jobs\SendQueuedMessage;

/**
 * #718: `OrderPaid`, `PaymentReceived` and `PaymentUnapplied` are fired inside
 * `RecordPaymentSuccess`'s transaction. What keeps the state right rolls back
 * with the payment (the Rechnung, ADR-0048); what only tells somebody about it
 * follows the commit and can no longer undo money that really moved.
 * Helper names prefixed `afterCommitPay*` (process-global).
 */
function afterCommitPayPending(string $status = 'pending'): array
{
    $order = Order::factory()->create(['status' => OrderStatus::from($status), 'total_gross' => '50.00', 'currency' => 'EUR']);
    $payment = Payment::factory()->create([
        'order_id' => $order->id,
        'provider' => 'stripe',
        'amount' => '50.00',
        'currency' => 'EUR',
    ]);

    return [$order, $payment];
}

it('queues every mail and notice on these events after the commit, and nothing else needs their order', function (string $class): void {
    expect(is_subclass_of($class, ShouldQueue::class))->toBeTrue("{$class} must be queued")
        ->and((new ReflectionClass($class))->getProperty('afterCommit')->getDefaultValue())->toBeTrue()
        ->and((new ReflectionClass($class))->getProperty('tries')->getDefaultValue())->toBeGreaterThan(1)
        ->and(method_exists($class, 'failed'))->toBeTrue("{$class} must report a loss after its retries");
})->with([
    SendPaymentReceivedMailOnOrderPaid::class,
    SendPickupCodeMailOnOrderPaid::class,
    NotifyOperatorsOnPaymentUnapplied::class,
]);

it('keeps the Rechnung inside the payment: the listener is synchronous', function (): void {
    expect(is_subclass_of(IssueInvoiceOnOrderPaid::class, ShouldQueue::class))->toBeFalse();
});

it('sends the payment-received mail only once the payment has committed, and not at all if it rolls back', function (): void {
    $brand = paidInvoiceBrand();
    Storage::fake('invoices');
    Queue::fake([SendQueuedMessage::class]);
    $this->travelTo(Carbon::parse('2026-09-28 10:00:00'));
    $payer = orderMailsRecipient($brand->id);
    $account = SettlementAccount::factory()->bankTransfer()->create();
    $mails = fn (): int => Queue::pushed(SendQueuedMessage::class)
        ->filter(fn (SendQueuedMessage $job): bool => $job->message->templateKey === 'commerce.payment-received')
        ->count();

    // Committed: the mail follows, and it finds the invoice the payment marked paid.
    $order = deferredInvoiceOrder(payer: $payer);
    deferredStart('bank_transfer', $account, $order);
    // The invoice must predate the payment (the mail reads it that way).
    $this->travelTo(Carbon::parse('2026-09-30 18:30:00'));
    $card = Payment::factory()->create(['order_id' => $order->id, 'provider' => 'stripe', 'amount' => $order->total_gross, 'currency' => $order->currency]);

    DB::transaction(function () use ($card, $mails): void {
        app(RecordPaymentSuccess::class)->handle($card);

        expect($mails())->toBe(0);
    });

    expect($mails())->toBe(1);

    // Rolled back: no payment, so no mail for it.
    $other = deferredInvoiceOrder(payer: $payer);
    deferredStart('bank_transfer', $account, $other);
    $lost = Payment::factory()->create(['order_id' => $other->id, 'provider' => 'stripe', 'amount' => $other->total_gross, 'currency' => $other->currency]);

    try {
        DB::transaction(function () use ($lost): void {
            app(RecordPaymentSuccess::class)->handle($lost);

            throw new RuntimeException('outer step failed');
        });
    } catch (RuntimeException) {
    }

    expect($mails())->toBe(1)
        ->and($other->fresh()->status)->toBe(OrderStatus::Pending)
        ->and($lost->fresh()->status)->toBe(PaymentStatus::Pending);
});

it('records the payment and pays the order although a metric cannot be written, and reports it', function (): void {
    $this->withBrand();
    Exceptions::fake();
    // The brand slug label comes through the cache store, which can fail on its own.
    Cache::partialMock()->shouldReceive('remember')
        ->withArgs(fn (string $key): bool => str_starts_with($key, 'platform:brand-slug:'))
        ->andThrow(new RuntimeException('redis down'));
    [$order, $payment] = afterCommitPayPending();

    app(RecordPaymentSuccess::class)->handle($payment);

    expect($payment->fresh()->status)->toBe(PaymentStatus::Succeeded)
        ->and($order->fresh()->status)->toBe(OrderStatus::Paid);
    Exceptions::assertReported(fn (RuntimeException $e): bool => $e->getMessage() === 'redis down');
});

it('keeps the payment when the operator notice for unapplied money fails, and logs the loss', function (): void {
    $this->withBrand();
    Log::spy();
    // The checkout-grace sweep called this order off; the money moved anyway.
    [$order, $payment] = afterCommitPayPending('cancelled');
    // The notice job reads the order; make that read fail, and only inside the
    // listener, so the payment's own reads are untouched.
    Order::retrieved(function (): void {
        foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS) as $frame) {
            if (($frame['class'] ?? null) === NotifyOperatorsOnPaymentUnapplied::class) {
                throw new LogicException('notice bug');
            }
        }
    });

    // The test queue is synchronous, so the failed job's exception surfaces
    // here; a real worker retries it. The payment was committed before it ran.
    expect(fn () => app(RecordPaymentSuccess::class)->handle($payment))->toThrow(LogicException::class);

    expect($payment->fresh()->status)->toBe(PaymentStatus::Succeeded)
        ->and($order->fresh()->status)->toBe(OrderStatus::Cancelled);
    Log::shouldHaveReceived('error')->withArgs(fn (string $message): bool => str_contains($message, 'payment-unapplied notice lost'));
});

it('still rolls the whole payment back when the Rechnung cannot be issued', function (): void {
    $this->withBrand();
    app()->bind(InvoiceWithholding::class, fn () => throw new LogicException('invoice bug'));
    [$order, $payment] = afterCommitPayPending();

    expect(fn () => app(RecordPaymentSuccess::class)->handle($payment))->toThrow(LogicException::class);

    expect($payment->fresh()->status)->toBe(PaymentStatus::Pending)
        ->and($order->fresh()->status)->toBe(OrderStatus::Pending)
        ->and($order->fresh()->paid_at)->toBeNull();
});
