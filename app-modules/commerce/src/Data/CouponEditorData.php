<?php

declare(strict_types=1);

namespace Konventix\Commerce\Data;

use Carbon\CarbonInterface;
use Konventix\Commerce\Enums\CouponStatus;
use Konventix\Commerce\Models\Coupon;
use Konventix\Commerce\Models\CouponAudience;
use Konventix\Commerce\Models\CouponTarget;
use Konventix\Platform\Targets\TargetDirectory;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * What the coupon editor shows of one coupon (coupons spec §9). A target or
 * audience event the directory can no longer name comes back with
 * `label: null` — the page prints "Unknown (kind · id)" beside its own
 * Remove button (spec §9, the ADR-0066 binding rule).
 */
#[TypeScript]
final class CouponEditorData extends Data
{
    /**
     * @param  list<array{kind: string, targetId: string, label: string|null}>  $targets
     * @param  list<array{rule: string, eventId: string, label: string|null}>  $audiences
     */
    public function __construct(
        public readonly string $id,
        public readonly string $brandName,
        public readonly string $name,
        public readonly string $kind,
        public readonly string $value,
        public readonly bool $combinable,
        public readonly string $startsAt,
        public readonly ?string $endsAt,
        public readonly ?string $minOrderGross,
        public readonly ?int $maxUses,
        public readonly ?int $maxUsesPerPerson,
        public readonly ?int $maxUnitsPerOrder,
        public readonly string $status,
        public readonly array $targets,
        public readonly array $audiences,
        public readonly int $uses,
        public readonly int $codes,
    ) {}

    /** Expects `CouponQuery`'s loads and counts. */
    public static function ofModel(Coupon $coupon, string $brandName, TargetDirectory $directory, CarbonInterface $now): self
    {
        return new self(
            id: (string) $coupon->getKey(),
            brandName: $brandName,
            name: $coupon->name,
            kind: $coupon->kind->value,
            value: (string) $coupon->value,
            combinable: (bool) $coupon->combinable,
            startsAt: $coupon->starts_at->toIso8601String(),
            endsAt: $coupon->ends_at?->toIso8601String(),
            minOrderGross: $coupon->min_order_gross === null ? null : (string) $coupon->min_order_gross,
            maxUses: $coupon->max_uses,
            maxUsesPerPerson: $coupon->max_uses_per_person,
            maxUnitsPerOrder: $coupon->max_units_per_order,
            status: CouponStatus::of($coupon, $now)->value,
            targets: array_values($coupon->targets->map(fn (CouponTarget $target): array => [
                'kind' => $target->kind->value,
                'targetId' => (string) $target->target_id,
                'label' => $directory->labelFor($target->kind->value, (string) $target->target_id),
            ])->all()),
            audiences: array_values($coupon->audiences->map(fn (CouponAudience $audience): array => [
                'rule' => $audience->rule->value,
                'eventId' => (string) $audience->event_id,
                'label' => $directory->labelFor('event', (string) $audience->event_id),
            ])->all()),
            uses: (int) ($coupon->uses_count ?? 0),
            codes: (int) ($coupon->codes_count ?? 0),
        );
    }
}
