<?php

declare(strict_types=1);

namespace Konventix\Commerce\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Konventix\Commerce\Actions\Concerns\ChecksConsoleBrand;
use Konventix\Commerce\Enums\Permission;
use Konventix\Commerce\Events\CommerceActionRecorded;
use Konventix\Commerce\Jobs\IssuePersonalCouponCodesJob;
use Konventix\Commerce\Models\Coupon;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\DryRunSafe;
use Konventix\Platform\Users\UserDirectory;

/**
 * Issues personal codes to named accounts (coupons spec §9, D-CPN-07): the
 * console and the Token API (Task 14) both end here with plain user ids.
 *
 * Only accounts holding a membership of the coupon's brand are kept — an id
 * from anywhere else is dropped, so neither a pasted list nor an API caller
 * can reach people this brand never had. The writing happens in queued
 * batches of `BATCH`, dispatched **after commit**: a Token API dry run
 * (which rolls back) queues nothing, and neither does a request that fails
 * after this call. Returns how many people were queued.
 */
final class IssuePersonalCouponCodes implements AuthorizesRows, AuthorizingAction, DryRunSafe
{
    use ChecksConsoleBrand;

    public const int BATCH = 200;

    public function __construct(private readonly UserDirectory $directory) {}

    public static function capability(): BackedEnum
    {
        return Permission::ManageCoupons;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $this->mayActOnRows($actor, $arguments);
    }

    /**
     * @param  list<string>  $userIds
     */
    public function handle(Coupon $coupon, array $userIds, bool $notify): int
    {
        if ($coupon->archived_at !== null) {
            throw ValidationException::withMessages(['recipients' => __('An archived coupon takes no new codes.')]);
        }

        $brandId = (string) $coupon->brand_id;
        $members = [];

        foreach (array_chunk(array_values(array_unique($userIds)), 1000) as $chunk) {
            array_push($members, ...array_map(strval(...), array_keys($this->directory->namesFor($chunk, [$brandId]))));
        }

        DB::transaction(function () use ($coupon, $brandId, $members, $notify): void {
            foreach (array_chunk($members, self::BATCH) as $batch) {
                IssuePersonalCouponCodesJob::dispatch((string) $coupon->getKey(), $brandId, $batch, $notify)->afterCommit();
            }
            CommerceActionRecorded::dispatch('commerce.coupon-codes.issue-queued', (string) $coupon->getKey(), $brandId, ['recipients' => count($members), 'notify' => $notify]);
        });

        return count($members);
    }
}
