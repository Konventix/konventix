<?php

declare(strict_types=1);

namespace Konventix\Platform\Pricing;

/**
 * What a set of codes does to a registration's price (coupons spec §6).
 * `refusals` maps each refused code (normalised) to the sentence the form
 * shows; `ok` is true only when nothing was refused. Money is decimal
 * strings in the brand's currency, never floats.
 */
final readonly class CouponQuoteResult
{
    /**
     * @param  array<string, string>  $refusals
     */
    public function __construct(
        public bool $ok,
        public array $refusals,
        public string $discountGross,
        public string $totalGross,
    ) {}

    /**
     * @return array{ok: bool, refusals: array<string, string>, discountGross: string, totalGross: string}
     */
    public function toArray(): array
    {
        return [
            'ok' => $this->ok,
            'refusals' => $this->refusals,
            'discountGross' => $this->discountGross,
            'totalGross' => $this->totalGross,
        ];
    }
}
