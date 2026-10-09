<?php

declare(strict_types=1);

namespace Konventix\Platform\Pricing;

/**
 * The default binding: no code is valid anywhere (coupons spec §6).
 *
 * Fails *closed*, unlike `NoEndPrices`: a code nobody can check must not
 * slip through as if it had been accepted. Commerce binds the real answer.
 */
final class NoCouponQuote implements CouponQuote
{
    public function quote(string $brandId, string $userId, array $codes, array $lines): CouponQuoteResult
    {
        return $this->refuse($codes);
    }

    public function reserve(string $brandId, string $userId, array $codes, array $lines, ?string $registrationId, ?string $waitlistEntryId): CouponQuoteResult
    {
        return $this->refuse($codes);
    }

    /**
     * @param  list<string>  $codes
     */
    private function refuse(array $codes): CouponQuoteResult
    {
        return new CouponQuoteResult(
            ok: $codes === [],
            refusals: array_fill_keys($codes, __('This code is not valid.')),
            discountGross: '0.00',
            totalGross: '0.00',
        );
    }
}
