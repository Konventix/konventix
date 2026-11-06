<?php

declare(strict_types=1);

namespace Konventix\Commerce\Actions;

use BackedEnum;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Konventix\Commerce\Actions\Concerns\ChecksConsoleBrand;
use Konventix\Commerce\Enums\OrderStatus;
use Konventix\Commerce\Enums\PaymentMethod;
use Konventix\Commerce\Enums\PaymentStatus;
use Konventix\Commerce\Enums\Permission;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Models\Payment;
use Konventix\Commerce\Models\SettlementAccount;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorContext;
use Konventix\Platform\Authorization\ActorType;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\MovesMoney;
use RuntimeException;

/**
 * An operator books money that arrived outside the platform: a bank
 * transfer, cash or a card terminal at the door (SPEC.md "Owns": marking a
 * transfer as received is a normal, supported flow, not a workaround;
 * ADR-0071, #359). It replaces the amount-less `BookManualPayment`.
 *
 * What is booked, how (`PaymentMethod`), when it arrived, the bank
 * statement text (`reference`), a free note and who pressed the button are
 * stored on the `payments` row. Until partial payments exist (#35) the
 * amount must equal the order's gross exactly.
 *
 * **Every booking settles through `RecordPaymentSuccess`**, the path every
 * provider's success takes: `PaymentReceived` (carrying the method),
 * `OrderPaid`, `OrderLineSettled` per cart line — without which a cart
 * order's registrations never confirm — and expiry of any stray deferred
 * row. The row settled is the order's pending bank-transfer or on-site
 * payment; where there is none, a new `manual` row is created (no PSP is
 * involved, so no settlement account is referenced).
 *
 * **A `cancelled` order takes the money but stays cancelled** (ADR-0057
 * point 9): a transfer that arrives after the order was called off is
 * recorded on a new `manual` row and `RecordPaymentSuccess` announces it as
 * `PaymentUnapplied` for the operator to decide on (refund, or re-sell).
 * Every other status than `pending` and `payment_reversed` is refused, and
 * so is an order settled outside this instance (#295).
 *
 * The order row is locked first and its status read under that lock, so a
 * payer's concurrent `StartDeferredSettlement` (which locks the same row)
 * either lands before the booking and is settled by it, or after it and is
 * refused because the order is paid.
 */
final class BookPayment implements AuthorizesRows, AuthorizingAction, MovesMoney
{
    use ChecksConsoleBrand;

    /** #449: how long an identical booking on a cancelled order counts as a double click. */
    public const DOUBLE_BOOKING_WINDOW_MINUTES = 10;

    public static function capability(): BackedEnum
    {
        return Permission::BookPayment;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $this->mayActOnRows($actor, $arguments);
    }

    public function __construct(
        private readonly RecordPaymentSuccess $recordPaymentSuccess,
        private readonly ActorContext $actorContext,
    ) {}

    public function handle(
        Order $order,
        PaymentMethod $method,
        string $amount,
        CarbonInterface $receivedAt,
        ?string $reference = null,
        ?string $note = null,
        bool $recordForCancelled = true,
    ): Order {
        // #295: before the status check, which would refuse a legacy order
        // too — but as "not pending", and the operator should read the real
        // reason: the money was taken by Eventula.
        if ($order->isLegacy()) {
            throw new RuntimeException(__('The order was settled outside this instance (:source); nothing can be booked against it.', ['source' => (string) $order->legacy_source]));
        }

        if ($receivedAt->greaterThan(now()->addMinute())) {
            throw new RuntimeException(__('The money cannot have been received in the future.'));
        }

        $reference = $this->blankToNull($reference);
        $note = $this->blankToNull($note);

        return DB::transaction(function () use ($order, $method, $amount, $receivedAt, $reference, $note, $recordForCancelled): Order {
            $locked = Order::withoutBrandScope()->whereKey($order->getKey())->lockForUpdate()->firstOrFail();

            // ADR-0057 point 3: a `payment_reversed` order is owed again
            // exactly as a pending one is — the door POS or a bank transfer
            // is one of the ways the money comes back. A cancelled one only
            // records the money (point 9); every other status stays refused.
            // A caller that hands the goods over against the money (the door
            // POS) must not take cash for an order that no longer yields
            // them: it asks for the refusal, decided here under the lock.
            // An abandoned checkout (D-CHK-01) is called off exactly as a
            // cancelled order is: money for it is recorded, never applied.
            $calledOff = $locked->status->isCalledOff();

            if ($calledOff && ! $recordForCancelled) {
                throw new RuntimeException(__('The order was cancelled in the meantime. Do not take the money.'));
            }

            if (! $calledOff && ! in_array($locked->status, [OrderStatus::Pending, OrderStatus::PaymentReversed], true)) {
                throw new RuntimeException($locked->status === OrderStatus::Paid
                    ? __('The order is already paid. Do not take the money again.')
                    : __('The order is :status; a payment cannot be booked against it.', ['status' => $locked->status->value]));
            }

            // Until #35 builds partial payments on this Action, the booking
            // is the whole receivable. Decimal strings, never floats.
            $gross = $locked->total_gross;

            if (! preg_match('/^\d{1,10}(\.\d{1,2})?$/', $amount) || ! is_numeric($amount) || bccomp($amount, $gross, 2) !== 0) {
                throw new RuntimeException(__('The amount must equal the order total until partial payments exist.'));
            }

            // The same money twice (a double click) is not a second
            // transfer: a cancelled order never turns paid, so the status
            // guard above cannot catch the repeat. A different amount or
            // reference is a different transfer and is recorded, and so is an
            // identical one after the window: a payer who really sent the
            // same transfer twice (#449).
            if ($calledOff && $this->alreadyRecorded($locked, $reference)) {
                throw new RuntimeException(__('A payment with the same amount and reference was already recorded for this order.'));
            }

            // A cancelled order's deferred rows were expired by the
            // cancellation, so it never finds one: the money is recorded
            // on a row of its own.
            $payment = $calledOff ? null : $locked->pendingPersonSettledPayment();

            $booking = [
                'method' => $method,
                'reference' => $reference,
                'note' => $note,
                'booked_by_user_id' => $this->bookedBy(),
                'received_at' => $receivedAt,
            ];

            if ($payment === null) {
                $payment = new Payment([
                    'order_id' => $locked->id,
                    'settlement_account_id' => null,
                    'provider' => SettlementAccount::PROVIDER_MANUAL,
                    'status' => PaymentStatus::Pending,
                    'amount' => $locked->total_gross,
                    'currency' => $locked->currency,
                    'external_id' => null,
                ]);
                // brand_id from the order, not ambient context (ADR-0010) —
                // booking happens on the operator admin host.
                $payment->forceFill(['brand_id' => $locked->brand_id]);
            }

            $payment->forceFill($booking)->save();

            $this->recordPaymentSuccess->handle($payment);

            return $order->refresh();
        });
    }

    /**
     * The person who pressed the button: the acting user, or the user an
     * API token acts for. A system actor books nothing here.
     */
    private function bookedBy(): ?string
    {
        $actor = $this->actorContext->current();

        if ($actor === null) {
            return null;
        }

        return $actor->type === ActorType::User ? $actor->id : $actor->onBehalfOfUserId();
    }

    private function alreadyRecorded(Order $order, ?string $reference): bool
    {
        $query = Payment::withoutBrandScope()
            ->where('order_id', $order->id)
            ->where('status', PaymentStatus::Succeeded->value)
            ->where('amount', $order->total_gross)
            ->where('created_at', '>=', now()->subMinutes(self::DOUBLE_BOOKING_WINDOW_MINUTES));

        return ($reference === null ? $query->whereNull('reference') : $query->where('reference', $reference))->exists();
    }

    private function blankToNull(?string $value): ?string
    {
        $value = $value === null ? null : trim($value);

        return $value === '' ? null : $value;
    }
}
