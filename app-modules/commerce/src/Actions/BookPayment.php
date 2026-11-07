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
use Konventix\Commerce\Events\CommerceActionRecorded;
use Konventix\Commerce\Exceptions\OrderRefusedException;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Models\Payment;
use Konventix\Commerce\Models\SettlementAccount;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorContext;
use Konventix\Platform\Authorization\ActorType;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\ChecksMoneyLimit;
use Konventix\Platform\Money\MoneyActor;
use Konventix\Platform\Money\MoneyLimit;
use Konventix\Platform\Money\MoneyMovement;
use Throwable;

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
 * **The token's money limit (#744, #743).** Booking attests that money moved
 * and marks the order paid, so a token may book only within its limit: the
 * order's gross is charged to it (`MoneyLimit::reserve`, movement key
 * `book:` + order, amount, reference and the payments already succeeded, so a
 * retry is one movement and a second real transfer on a cancelled order is
 * another). The check sits here, after the guards have passed on an unlocked
 * read and BEFORE the transaction: a refusal writes its denial audit after the
 * limit's own transaction, which an outer one would roll back. The room is
 * given back only when the booking failed before it was recorded; a failure
 * after that keeps it. A person and the system pass untouched.
 *
 * The order row is locked first and its status read under that lock, so a
 * payer's concurrent `StartDeferredSettlement` (which locks the same row)
 * either lands before the booking and is settled by it, or after it and is
 * refused because the order is paid.
 */
final class BookPayment implements AuthorizesRows, AuthorizingAction, ChecksMoneyLimit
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
        private readonly MoneyLimit $moneyLimit,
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
            throw OrderRefusedException::because(__('The order was settled outside this instance (:source); nothing can be booked against it.', ['source' => (string) $order->legacy_source]));
        }

        if ($receivedAt->greaterThan(now()->addMinute())) {
            throw OrderRefusedException::because(__('The money cannot have been received in the future.'));
        }

        $reference = $this->blankToNull($reference);
        $note = $this->blankToNull($note);

        // The same guards the locked read makes, on an unlocked one, so a booking that
        // would be refused never takes room in a token's limit.
        $fresh = Order::withoutBrandScope()->whereKey($order->getKey())->firstOrFail();
        $refusal = $this->refusal($fresh, $amount, $recordForCancelled);

        if ($refusal !== null) {
            throw $refusal;
        }

        $reservation = $this->moneyLimit->reserve($this->movement($fresh, $reference));
        $booked = false;

        try {
            $result = DB::transaction(function () use ($order, $method, $amount, $receivedAt, $reference, $note, $recordForCancelled, &$booked): Order {
                $locked = Order::withoutBrandScope()->whereKey($order->getKey())->lockForUpdate()->firstOrFail();

                $refusal = $this->refusal($locked, $amount, $recordForCancelled);

                if ($refusal !== null) {
                    throw $refusal;
                }

                // ADR-0057 point 3 and 9: a cancelled (or abandoned) order only records the money.
                $calledOff = $locked->status->isCalledOff();

                // The same money twice (a double click) is not a second
                // transfer: a cancelled order never turns paid, so the status
                // guard cannot catch the repeat. A different amount or
                // reference is a different transfer and is recorded, and so is an
                // identical one after the window: a payer who really sent the
                // same transfer twice (#449).
                if ($calledOff && $this->alreadyRecorded($locked, $reference)) {
                    throw OrderRefusedException::because(__('A payment with the same amount and reference was already recorded for this order.'));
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

                CommerceActionRecorded::dispatch('commerce.order.payment-booked', (string) $locked->getKey(), (string) $locked->brand_id, [
                    'method' => $method->value,
                    'amount' => (string) $locked->total_gross,
                    'currency' => $locked->currency,
                    'order_was_called_off' => $calledOff,
                ]);

                $booked = true;

                return $order->refresh();
            });
        } catch (Throwable $e) {
            if (! $booked) {
                // Rolled back before anything was recorded: nothing moved, the room goes back.
                $reservation->release();
            }

            throw $e;
        }

        $reservation->confirm();

        return $result;
    }

    /**
     * Why this order takes no booking now, or null (ADR-0057 point 3 and 9). A
     * `payment_reversed` order is owed again exactly as a pending one is; a
     * cancelled one only records the money; every other status stays refused.
     * A caller that hands the goods over against the money (the door POS) must
     * not take cash for an order that no longer yields them: it asks for the
     * refusal.
     */
    private function refusal(Order $order, string $amount, bool $recordForCancelled): ?OrderRefusedException
    {
        $calledOff = $order->status->isCalledOff();

        if ($calledOff && ! $recordForCancelled) {
            return OrderRefusedException::because(__('The order was cancelled in the meantime. Do not take the money.'));
        }

        if (! $calledOff && ! in_array($order->status, [OrderStatus::Pending, OrderStatus::PaymentReversed], true)) {
            return OrderRefusedException::because($order->status === OrderStatus::Paid
                ? __('The order is already paid. Do not take the money again.')
                : __('The order is :status; a payment cannot be booked against it.', ['status' => $order->status->value]));
        }

        // Until #35 builds partial payments on this Action, the booking
        // is the whole receivable. Decimal strings, never floats.
        if (! preg_match('/^\d{1,10}(\.\d{1,2})?$/', $amount) || ! is_numeric($amount) || bccomp($amount, (string) $order->total_gross, 2) !== 0) {
            return OrderRefusedException::because(__('The amount must equal the order total until partial payments exist.'), 'amount');
        }

        return null;
    }

    private function movement(Order $order, ?string $reference): MoneyMovement
    {
        $current = $this->actorContext->current();
        $gross = (string) $order->total_gross;

        return new MoneyMovement(
            actor: $current === null ? new MoneyActor(ActorType::System, 'none') : MoneyActor::of($current),
            cents: MoneyMovement::centsOf($gross),
            currency: $order->currency,
            action: 'commerce.book-payment',
            subjectType: 'order',
            subjectId: (string) $order->getKey(),
            key: 'book:'.sha1(implode('|', [
                $order->getKey(),
                $gross,
                $reference ?? '',
                Payment::withoutBrandScope()->where('order_id', $order->getKey())->where('status', PaymentStatus::Succeeded->value)->count(),
            ])),
            brandId: $order->brand_id,
        );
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
