<?php

declare(strict_types=1);

namespace Konventix\Commerce\Data;

use Carbon\CarbonInterface;
use Konventix\Commerce\Coupons\CouponSummary;
use Konventix\Commerce\Models\CouponCode;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One personal coupon code as its owner sees it on My account → Coupons
 * (#440, coupons spec §6): the code, what it takes off, what it is for and
 * until when, and where it stands.
 *
 * `status` — `usable`: `ValidateCouponCode::availablePersonalCodes()` named
 * it (usable now, a use left); `used`: not usable and the owner has used it
 * (`$code->uses`, the `counting()` count the controller loads); `upcoming`:
 * its coupon has not started; `switched_off`: the code or its coupon is
 * switched off or archived; `expired`: anything else — ended, or exhausted
 * by others.
 * The cart decides what applies; this page never re-derives the limits.
 *
 * `appliesTo` is the targets' labels from Platform's `TargetDirectory`; a
 * target that no longer exists is left out, and an empty list means the
 * whole brand.
 */
#[TypeScript]
final class MyCouponData extends Data
{
    /**
     * @param  list<string>  $appliesTo
     */
    public function __construct(
        public readonly string $id,
        public readonly string $code,
        public readonly string $name,
        public readonly string $summary,
        public readonly array $appliesTo,
        public readonly string $validFrom,
        public readonly ?string $validUntil,
        public readonly string $status,
    ) {}

    /**
     * @param  list<string>  $appliesTo
     */
    public static function ofCode(CouponCode $code, bool $usable, array $appliesTo, CarbonInterface $now, string $currency): self
    {
        $coupon = $code->coupon;
        $uses = (int) $code->getAttribute('uses');

        $status = match (true) {
            $usable => 'usable',
            $uses > 0 => 'used',
            $code->disabled_at !== null || $coupon->disabled_at !== null || $coupon->archived_at !== null => 'switched_off',
            $coupon->starts_at->isAfter($now) => 'upcoming',
            default => 'expired',
        };

        return new self(
            id: (string) $code->getKey(),
            code: $code->code,
            name: $coupon->name,
            summary: CouponSummary::of($coupon, $currency),
            appliesTo: $appliesTo,
            validFrom: $coupon->starts_at->toIso8601String(),
            validUntil: $coupon->ends_at?->toIso8601String(),
            status: $status,
        );
    }
}
