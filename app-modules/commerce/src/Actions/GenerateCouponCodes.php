<?php

declare(strict_types=1);

namespace Konventix\Commerce\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Konventix\Commerce\Actions\Concerns\ChecksConsoleBrand;
use Konventix\Commerce\Coupons\CouponCodeGenerator;
use Konventix\Commerce\Enums\Permission;
use Konventix\Commerce\Events\CommerceActionRecorded;
use Konventix\Commerce\Models\Coupon;
use Konventix\Commerce\Models\CouponCode;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\DryRunSafe;

/**
 * N anonymous single-use codes for flyers and goodie bags (coupons spec
 * §9): ten characters from the unambiguous alphabet, one use each, nobody's
 * in particular. At most `MAX` per call; the CSV export hands them out.
 */
final class GenerateCouponCodes implements AuthorizesRows, AuthorizingAction, DryRunSafe
{
    use ChecksConsoleBrand;

    public const int MAX = 1000;

    public function __construct(private readonly CouponCodeGenerator $generator) {}

    public static function capability(): BackedEnum
    {
        return Permission::ManageCoupons;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $this->mayActOnRows($actor, $arguments);
    }

    /**
     * @return list<CouponCode>
     */
    public function handle(Coupon $coupon, int $count): array
    {
        if ($count < 1 || $count > self::MAX) {
            throw ValidationException::withMessages(['count' => __('Generate between 1 and :max codes at once.', ['max' => self::MAX])]);
        }

        if ($coupon->archived_at !== null) {
            throw ValidationException::withMessages(['count' => __('An archived coupon takes no new codes.')]);
        }

        return DB::transaction(function () use ($coupon, $count): array {
            $now = now();
            $ids = [];
            $rows = [];

            foreach ($this->generator->generate((string) $coupon->brand_id, $count) as $code) {
                $ids[] = $id = (string) Str::ulid();
                $rows[] = [
                    'id' => $id,
                    'brand_id' => $coupon->brand_id,
                    'coupon_id' => $coupon->getKey(),
                    'code' => $code,
                    'owner_user_id' => null,
                    'max_uses' => 1,
                    'disabled_at' => null,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }

            foreach (array_chunk($rows, 500) as $chunk) {
                CouponCode::withoutBrandScope()->insert($chunk);
            }

            CommerceActionRecorded::dispatch('commerce.coupon-codes.generated', (string) $coupon->getKey(), (string) $coupon->brand_id, ['count' => count($ids)]);

            return array_values(CouponCode::withoutBrandScope()->whereIn('id', $ids)->orderBy('id')->get()->all());
        });
    }
}
