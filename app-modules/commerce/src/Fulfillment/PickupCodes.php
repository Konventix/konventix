<?php

declare(strict_types=1);

namespace Konventix\Commerce\Fulfillment;

use Closure;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Konventix\Commerce\Models\Order;
use RuntimeException;

/**
 * Draws and stores the pickup code of a paid pickup order (F5c, D-COM-22).
 * Called by `RecordPaymentSuccess` in the transaction that marks the order
 * paid, next to `PaidHandoverLines` — so a code exists exactly when the
 * order is paid, never before, and never for an order with nothing to
 * collect (`FulfillmentType::none`, shipping).
 *
 * **Once per order.** An order repaid after a reversal (ADR-0057) keeps the
 * code it had: a guest who printed it must not find it dead.
 *
 * **Unique per brand.** A candidate that is taken is drawn again before
 * anything is written; the unique index `(brand_id, pickup_code)` stays the
 * last word for a race, and the write runs in its own savepoint so a
 * violation rolls back to it instead of aborting the payment's transaction
 * (Postgres refuses every statement after one), and the next candidate is
 * tried.
 */
final class PickupCodes
{
    /** Draws before giving up; 31^8 codes make even a second draw a freak. */
    private const int ATTEMPTS = 8;

    /**
     * @param  (Closure(): string)|null  $draw  where candidates come from; the generator unless a test says otherwise
     */
    public function __construct(private readonly ?Closure $draw = null) {}

    /**
     * The order's code — the one it already has, or a new one — or null for
     * an order that has nothing to collect. The order row is expected to be
     * locked by the caller.
     */
    public function assign(Order $order): ?string
    {
        if (! $order->fulfillment_type->needsHandover()) {
            return null;
        }

        if ($order->pickup_code !== null) {
            return $order->pickup_code;
        }

        for ($attempt = 0; $attempt < self::ATTEMPTS; $attempt++) {
            $code = $this->draw === null ? PickupCode::generate() : ($this->draw)();

            if ($this->isTaken((string) $order->brand_id, $code)) {
                continue;
            }

            try {
                DB::transaction(fn () => $order->forceFill(['pickup_code' => $code])->save());
            } catch (UniqueConstraintViolationException) {
                $order->forceFill(['pickup_code' => null]);

                continue;
            }

            return $code;
        }

        // Unreachable in practice; refusing loudly beats an order without a
        // code that nobody can collect.
        throw new RuntimeException("No free pickup code for order [{$order->getKey()}] after ".self::ATTEMPTS.' draws.');
    }

    private function isTaken(string $brandId, string $code): bool
    {
        return Order::withoutBrandScope()
            ->where('brand_id', $brandId)
            ->where('pickup_code', $code)
            ->exists();
    }
}
