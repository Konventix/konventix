<?php

declare(strict_types=1);

namespace Konventix\Commerce\Coupons;

use Konventix\Commerce\Data\AvailableCouponData;
use Konventix\Commerce\Models\CouponCode;
use Konventix\Platform\Models\Scopes\BrandScope;
use Konventix\Platform\Operators\OperatorSettings;
use RuntimeException;

/**
 * What a code entry point may offer (coupons spec D-CPN-08, D-CPN-14): the
 * field shows only while the brand has a usable shareable code, and
 * "Available for you" lists only the person's own usable codes that apply
 * to what is being bought. Read-only; escapes `BrandScope` and filters on
 * the brand it is given, because a slot closure may run on any host.
 *
 * "Does this brand have a shareable code" is `ValidateCouponCode`'s one rule
 * (D-CPN-14), the same the cart asks.
 */
final class CouponOffers
{
    public function __construct(
        private readonly ValidateCouponCode $validator,
        private readonly CouponPricer $pricer,
        private readonly OperatorSettings $operatorSettings,
    ) {}

    public function brandHasShareableCodes(string $brandId): bool
    {
        return $this->validator->acceptsSharedCodes($brandId);
    }

    /**
     * @return list<array{code: string, name: string, summary: string, validUntil: ?string}>
     */
    public function personalFor(string $brandId, string $userId, CouponSubject $subject): array
    {
        try {
            $currency = $this->operatorSettings->currencyForBrand($brandId);
        } catch (RuntimeException) {
            return [];
        }

        return array_values($this->validator->availablePersonalCodes($brandId, $userId)
            ->filter(function (CouponCode $code) use ($subject): bool {
                $code->coupon->loadMissing(['targets' => fn ($query) => $query->withoutGlobalScope(BrandScope::class)]);

                return $this->pricer->matches($code->coupon, $subject);
            })
            ->map(static function (CouponCode $code) use ($currency): array {
                $offer = AvailableCouponData::ofCode($code, $currency);

                return ['code' => $offer->code, 'name' => $offer->name, 'summary' => $offer->summary, 'validUntil' => $offer->validUntil];
            })
            ->all());
    }

    /**
     * "Available for you" on the cart: the person's usable personal codes
     * that are not already applied. Audience and lines are judged when a
     * code is applied, not here (D-CPN-08).
     *
     * @param  list<string>  $appliedCodeIds
     * @return list<AvailableCouponData>
     */
    public function personalForCart(string $brandId, string $userId, string $currency, array $appliedCodeIds): array
    {
        return array_values($this->validator->availablePersonalCodes($brandId, $userId)
            ->reject(static fn (CouponCode $code): bool => in_array((string) $code->getKey(), $appliedCodeIds, true))
            ->map(static fn (CouponCode $code): AvailableCouponData => AvailableCouponData::ofCode($code, $currency))
            ->all());
    }
}
