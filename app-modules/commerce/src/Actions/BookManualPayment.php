<?php

declare(strict_types=1);

namespace Konventix\Commerce\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Konventix\Commerce\Actions\Concerns\ChecksConsoleBrand;
use Konventix\Commerce\Enums\OrderStatus;
use Konventix\Commerce\Enums\Permission;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Models\SettlementAccount;
use Konventix\Commerce\Settlement\ManualSettlementAdapter;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use RuntimeException;

/**
 * First-class manual payment booking (SPEC.md "Owns": "an organizer marking
 * a bank transfer as received is a normal, supported flow, not a
 * workaround"). Guards the order state, then delegates to
 * `ManualSettlementAdapter`, which marks paid and emits `OrderPaid` — the
 * event Registration consumes (ADR-0006).
 *
 * The account id is always the `manual` sentinel: a bank transfer booked by
 * hand involves no PSP, so a live Stripe/Mollie/Unzer account is
 * deliberately never referenced here — the adapter contract is
 * account-scoped on every call (ADR-0007) even where no PSP is involved.
 *
 * **An order awaiting a transfer or a payment at the entrance** (ADR-0071)
 * is the exception: the booking settles that pending row through
 * `RecordPaymentSuccess`, the path every provider's success takes. It
 * emits `PaymentReceived`/`OrderPaid` with the deferred provider as the
 * settlement method, `OrderLineSettled` per cart line — without which a
 * cart order's registrations never confirm — and expires any stray
 * deferred row. The amount is the row's own, the order's gross when the
 * payer chose (final review C1, #357). #359's `BookPayment` replaces this.
 *
 * The order row is locked first and its status read under that lock, so a
 * payer's concurrent `StartDeferredSettlement` (which locks the same row)
 * either lands before the booking and is settled by it, or after it and is
 * refused because the order is paid.
 */
final class BookManualPayment implements AuthorizesRows, AuthorizingAction
{
    use ChecksConsoleBrand;

    public static function capability(): BackedEnum
    {
        return Permission::BookManualPayment;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $this->mayActOnRows($actor, $arguments);
    }

    public function __construct(
        private readonly ManualSettlementAdapter $adapter,
        private readonly RecordPaymentSuccess $recordPaymentSuccess,
    ) {}

    public function handle(Order $order): Order
    {
        // #295: before the status check, which would refuse a legacy order
        // too — but as "not pending", and the operator should read the real
        // reason: the money was taken by Eventula.
        if ($order->isLegacy()) {
            throw new RuntimeException("Order [{$order->id}] was settled outside this instance ({$order->legacy_source}); nothing can be booked against it.");
        }

        return DB::transaction(function () use ($order): Order {
            $locked = Order::withoutBrandScope()->whereKey($order->getKey())->lockForUpdate()->firstOrFail();

            // ADR-0057 point 3: a `payment_reversed` order is owed again
            // exactly as a pending one is — the door POS or a bank transfer
            // is one of the ways the money comes back, alongside the pay
            // link (`RecordPaymentSuccess`). Every other status stays
            // refused.
            if (! in_array($locked->status, [OrderStatus::Pending, OrderStatus::PaymentReversed], true)) {
                throw new RuntimeException(sprintf(
                    'Order [%s] is not pending or payment_reversed (status: %s) — only one of those can take a manual payment.',
                    $locked->id,
                    $locked->status->value,
                ));
            }

            $personSettled = $locked->pendingPersonSettledPayment();

            // A pending bank-transfer, on-site or legacy manual row is
            // settled through the one success path.
            if ($personSettled !== null) {
                $this->recordPaymentSuccess->handle($personSettled);

                return $order->refresh();
            }

            // The caller's instance, as before this lock existed: the
            // adapter marks it paid and refreshes it in place.
            return $this->adapter->markOrderPaid(
                accountId: SettlementAccount::PROVIDER_MANUAL,
                order: $order,
                amountPaid: $locked->total_gross,
                currency: $locked->currency,
                settlementMethod: SettlementAccount::PROVIDER_MANUAL,
            );
        });
    }
}
