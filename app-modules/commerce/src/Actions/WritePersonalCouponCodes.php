<?php

declare(strict_types=1);

namespace Konventix\Commerce\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Konventix\Commerce\Coupons\CouponCodeGenerator;
use Konventix\Commerce\Enums\Permission;
use Konventix\Commerce\Models\Coupon;
use Konventix\Commerce\Models\CouponCode;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorType;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;

/**
 * One batch of personal codes (coupons spec §9, D-CPN-07): one code per
 * person and coupon, bound to the account. Somebody who already holds one is
 * skipped, so issuing the same audience again adds only the people who came
 * since; `insertOrIgnore` lets the unique `(coupon_id, owner_user_id)` index
 * settle a race between two batches instead of failing the job. Returns only
 * the codes this call created — the ones a notice is owed for.
 *
 * Reached only through `IssuePersonalCouponCodesJob` (`commerce:coupons`).
 */
final class WritePersonalCouponCodes implements AuthorizesRows, AuthorizingAction
{
    public function __construct(private readonly CouponCodeGenerator $generator) {}

    public static function capability(): BackedEnum
    {
        return Permission::ManageCoupons;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $actor->type === ActorType::System;
    }

    /**
     * @param  list<string>  $userIds
     * @return list<CouponCode>
     */
    public function handle(Coupon $coupon, array $userIds): array
    {
        return DB::transaction(function () use ($coupon, $userIds): array {
            $userIds = array_values(array_unique($userIds));

            $holding = CouponCode::withoutBrandScope()
                ->where('coupon_id', $coupon->getKey())
                ->whereIn('owner_user_id', $userIds)
                ->pluck('owner_user_id')
                ->map(strval(...))
                ->all();

            $new = array_values(array_diff($userIds, $holding));

            if ($new === []) {
                return [];
            }

            $codes = $this->generator->generate((string) $coupon->brand_id, count($new));
            $now = now();
            $ids = [];
            $rows = [];

            foreach ($new as $index => $userId) {
                $ids[] = $id = (string) Str::ulid();
                $rows[] = [
                    'id' => $id,
                    'brand_id' => $coupon->brand_id,
                    'coupon_id' => $coupon->getKey(),
                    'code' => $codes[$index],
                    'owner_user_id' => $userId,
                    'max_uses' => null,
                    'disabled_at' => null,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }

            CouponCode::withoutBrandScope()->insertOrIgnore($rows);

            $created = CouponCode::withoutBrandScope()->whereIn('id', $ids)->orderBy('id')->get();

            // `insertOrIgnore` swallows a unique-index collision silently: a
            // concurrent batch that got the person first (fine, they hold a
            // code) or a code string that collided (the person got nothing).
            // Either way the shortfall is worth a line, never an exception.
            if ($created->count() < count($new)) {
                $createdFor = $created->pluck('owner_user_id')->map(strval(...))->all();

                Log::warning('Personal coupon codes skipped by the unique indexes', [
                    'coupon_id' => (string) $coupon->getKey(),
                    'brand_id' => (string) $coupon->brand_id,
                    'skipped_user_ids' => array_values(array_diff($new, $createdFor)),
                ]);
            }

            return array_values($created->all());
        });
    }
}
