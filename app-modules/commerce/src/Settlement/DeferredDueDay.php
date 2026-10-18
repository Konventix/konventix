<?php

declare(strict_types=1);

namespace Konventix\Commerce\Settlement;

use Carbon\Carbon;
use Carbon\CarbonInterface;
use Konventix\Commerce\Models\Order;
use Konventix\Messaging\Sending\ResolveBrandTimezone;

/**
 * The one reading of a transfer's due day: a calendar date counted in the
 * brand's own zone — the zone `BankTransferSettlementAdapter` counted the day
 * in. `PaymentWindow` (deadline, overdue flag) and `CommerceGauges` (overdue
 * gauge) both ask here, so the two cannot drift apart.
 */
final class DeferredDueDay
{
    public function __construct(private readonly ResolveBrandTimezone $brandTimezone) {}

    /**
     * Today's date (Y-m-d) in the brand's own calendar.
     */
    public function todayFor(string $brandId): string
    {
        return now($this->brandTimezone->handle($brandId))->toDateString();
    }

    /**
     * The last second of the order's due day in the brand's zone, as a UTC
     * instant; null without a due day. End of day in UTC would read as the
     * next morning in a zone east of it (a Berlin transfer due the 5th shown
     * as "06.10. 01:59").
     */
    public function endsAt(Order $order): ?CarbonInterface
    {
        if ($order->settlement_due_on === null) {
            return null;
        }

        return Carbon::parse(
            $order->settlement_due_on->toDateString(),
            $this->brandTimezone->handle($order->brand_id),
        )->endOfDay()->utc();
    }

    /**
     * Whether the due day has fully passed at the brand: today there is
     * later than the day. The due day itself is not overdue. `$dueOn` is a
     * date or a date-time string; only its first ten characters count.
     */
    public function hasPassed(string $brandId, string $dueOn): bool
    {
        return $this->todayFor($brandId) > substr($dueOn, 0, 10);
    }
}
