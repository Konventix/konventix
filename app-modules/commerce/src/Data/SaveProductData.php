<?php

declare(strict_types=1);

namespace Konventix\Commerce\Data;

use Carbon\CarbonImmutable;
use Konventix\Commerce\Actions\SaveProduct;
use Konventix\Commerce\Enums\AgeRestriction;
use Konventix\Commerce\Enums\FulfillmentType;
use Konventix\Commerce\Enums\PriceDisplay;
use Konventix\Commerce\Enums\TaxClass;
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
use Spatie\LaravelData\Attributes\Validation\Ulid;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * The product editor's save form (ADR-0009, ADR-0047, Task 7) — one Data
 * class for both create and update, per
 * {@see SaveProduct::handle()}. Carries no
 * `brandId`: creation resolves the brand from the console's own selection
 * (`ConsoleSelection`), the way the rest of the operator console does.
 *
 * `$stockCapacity` is read only when `$variants` is empty — it seeds the
 * single implicit variant every product needs (`Product::isSoldOut()`'s
 * contract); once the product carries real variants, each row's own
 * `stockCapacity` is what counts.
 *
 * F5a (D-COM-26, D-COM-33), appended with defaults so every earlier caller
 * stays valid: `$categoryId` (a category of the same brand, or none),
 * `$ageRestriction`, `$preOrderDeadlineAt` (an ISO-8601 instant with an
 * offset, in and out, like a sales window — the browser resolves its
 * `datetime-local` value, `preOrderDeadlineInstant()` normalises it to UTC)
 * and `$depositGross` (the deposit per unit, **gross** — VAT included, the
 * amount the buyer pays, D-COM-34 — unlike the price; empty or zero means
 * none, and a variant may override it).
 *
 * F5b (D-COM-21, D-COM-28): `$fulfillmentType`, defaulted to `none` so every
 * earlier caller stays valid. `SaveProduct` refuses `shipping` (an enum case
 * only) and a `pickup_at_event` product without an event.
 */
#[TypeScript]
final class SaveProductData extends Data
{
    /**
     * @param  list<ProductVariantData>  $variants
     * @param  numeric-string|null  $depositGross  validated by the regex below
     */
    public function __construct(
        #[Required, StringType, Max(120)]
        public readonly string $name,
        #[Required, StringType, Max(80), Regex('/^[a-z0-9]+(?:-[a-z0-9]+)*$/')]
        public readonly string $slug,
        #[Nullable, StringType]
        public readonly ?string $description,
        #[Nullable, Ulid]
        public readonly ?string $eventId,
        #[Nullable, Ulid]
        public readonly ?string $imageMediaId,
        public readonly TaxClass $taxClass,
        #[Required, Regex('/^\d+(\.\d{1,2})?$/')]
        public readonly string $unitAmountNet,
        public readonly PriceDisplay $priceDisplay,
        #[BooleanType]
        public readonly bool $published,
        #[Nullable, IntegerType, Min(0)]
        public readonly ?int $stockCapacity,
        #[Present, ArrayType, Max(20), DataCollectionOf(ProductVariantData::class)]
        public readonly array $variants,
        #[Nullable, Ulid]
        public readonly ?string $categoryId = null,
        public readonly AgeRestriction $ageRestriction = AgeRestriction::None,
        #[Nullable, Date]
        public readonly ?string $preOrderDeadlineAt = null,
        #[Nullable, Regex('/^\d+(\.\d{1,2})?$/')]
        public readonly ?string $depositGross = null,
        public readonly FulfillmentType $fulfillmentType = FulfillmentType::None,
    ) {}

    /**
     * The submitted deadline as an absolute moment in UTC.
     *
     * `products.pre_order_deadline_at` is a zone-less column and Eloquent
     * writes a Carbon in whatever zone it carries, so a value parsed as
     * `+02:00` would be stored as its local digits and read back two hours
     * wrong (#237, the same normalisation `RegistrationTypeData` makes).
     */
    public function preOrderDeadlineInstant(): ?CarbonImmutable
    {
        return $this->preOrderDeadlineAt === null || $this->preOrderDeadlineAt === ''
            ? null
            : CarbonImmutable::parse($this->preOrderDeadlineAt)->utc();
    }
}
