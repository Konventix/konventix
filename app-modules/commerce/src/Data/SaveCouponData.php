<?php

declare(strict_types=1);

namespace Konventix\Commerce\Data;

use Carbon\CarbonImmutable;
use Konventix\Commerce\Enums\CouponKind;
use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Attributes\Validation\ArrayType;
use Spatie\LaravelData\Attributes\Validation\BooleanType;
use Spatie\LaravelData\Attributes\Validation\Date;
use Spatie\LaravelData\Attributes\Validation\IntegerType;
use Spatie\LaravelData\Attributes\Validation\Max;
use Spatie\LaravelData\Attributes\Validation\Min;
use Spatie\LaravelData\Attributes\Validation\Nullable;
use Spatie\LaravelData\Attributes\Validation\Present;
use Spatie\LaravelData\Attributes\Validation\Regex;
use Spatie\LaravelData\Attributes\Validation\Required;
use Spatie\LaravelData\Attributes\Validation\StringType;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * The coupon editor's save form (coupons spec §4, §9) — one Data class for
 * create and update, and for the Token API (Task 14). Carries no `brandId`:
 * the console resolves the brand from its own selection, the API from the
 * URL. Which value and limits a *kind* may carry is `SaveCoupon`'s rule,
 * because a static ruleset cannot see across fields that way.
 *
 * `startsAt`/`endsAt` are instants with an offset (`RegistrationTypeData`'s
 * #237 rule): the browser resolves its `datetime-local` value before
 * sending, and the instants below normalise whatever offset arrives to UTC.
 */
#[TypeScript]
final class SaveCouponData extends Data
{
    /**
     * @param  list<CouponTargetData>  $targets
     * @param  list<CouponAudienceData>  $audiences
     */
    public function __construct(
        #[Required, StringType, Max(120)]
        public readonly string $name,
        public readonly CouponKind $kind,
        #[Required, Regex('/^\d{1,10}(\.\d{1,2})?$/')]
        public readonly string $value,
        #[BooleanType]
        public readonly bool $combinable,
        #[Required, Date]
        public readonly string $startsAt,
        #[Nullable, Date]
        public readonly ?string $endsAt,
        #[Nullable, Regex('/^\d{1,10}(\.\d{1,2})?$/')]
        public readonly ?string $minOrderGross,
        #[Nullable, IntegerType, Min(1)]
        public readonly ?int $maxUses,
        #[Nullable, IntegerType, Min(1)]
        public readonly ?int $maxUsesPerPerson,
        #[Nullable, IntegerType, Min(1)]
        public readonly ?int $maxUnitsPerOrder,
        #[Present, ArrayType, Max(200), DataCollectionOf(CouponTargetData::class)]
        public readonly array $targets,
        #[Present, ArrayType, Max(20), DataCollectionOf(CouponAudienceData::class)]
        public readonly array $audiences,
    ) {}

    /**
     * Written out in full: laravel-data replaces the inferred ruleset for a
     * key returned here (`RegistrationTypeData::rules()` explains the trap).
     *
     * @return array<string, array<int, string>>
     */
    public static function rules(): array
    {
        return [
            'endsAt' => ['nullable', 'date', 'after:startsAt'],
        ];
    }

    public function startsAtInstant(): CarbonImmutable
    {
        return CarbonImmutable::parse($this->startsAt)->utc();
    }

    public function endsAtInstant(): ?CarbonImmutable
    {
        return $this->endsAt === null || $this->endsAt === '' ? null : CarbonImmutable::parse($this->endsAt)->utc();
    }
}
