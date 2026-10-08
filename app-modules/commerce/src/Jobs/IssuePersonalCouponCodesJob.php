<?php

declare(strict_types=1);

namespace Konventix\Commerce\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Foundation\Queue\Queueable;
use Konventix\Commerce\Actions\WritePersonalCouponCodes;
use Konventix\Commerce\Models\Coupon;
use Konventix\Commerce\Models\CouponCode;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;

/**
 * One batch of a personal issue (coupons spec §9): writes the codes as
 * `commerce:coupons` with the brand stated (ADR-0010 — a worker has no
 * brand in context). Retries are safe: a person who got a code in a first
 * attempt is skipped by the second. `$notify` is honoured by Task 12.
 */
final class IssuePersonalCouponCodesJob implements ShouldQueue
{
    use Dispatchable, Queueable;

    public int $tries = 3;

    /**
     * @param  list<string>  $userIds
     */
    public function __construct(
        public readonly string $couponId,
        public readonly string $brandId,
        public readonly array $userIds,
        public readonly bool $notify,
    ) {}

    public function handle(ActionDispatcher $dispatcher): void
    {
        $coupon = Coupon::withoutBrandScope()
            ->where('brand_id', $this->brandId)
            ->whereKey($this->couponId)
            ->first();

        if ($coupon === null || $coupon->archived_at !== null) {
            return;
        }

        /** @var list<CouponCode> $issued */
        $issued = $dispatcher->as(Actor::system('commerce:coupons'))
            ->dispatch(WritePersonalCouponCodes::class, $coupon, $this->userIds);

        unset($issued); // Task 12 notifies the new owners here.
    }
}
