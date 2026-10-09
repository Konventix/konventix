<?php

declare(strict_types=1);

namespace Konventix\Commerce\Coupons;

use Konventix\Commerce\Models\CouponCode;

/**
 * Codes nobody types wrong (coupons spec §9): ten characters from an
 * alphabet without 0/O, 1/I/L — 32^10 ≈ 10^15 per brand, so guessing is
 * hopeless behind the apply throttle. Unique per brand: a candidate that is
 * already taken is drawn again before anything is written; the unique index
 * stays the last word for a race.
 */
final class CouponCodeGenerator
{
    public const string ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

    public const int LENGTH = 10;

    /**
     * @return list<string>
     */
    public function generate(string $brandId, int $count): array
    {
        /** @var list<string> $codes */
        $codes = [];

        while (count($codes) < $count) {
            $candidates = [];

            for ($i = count($codes); $i < $count; $i++) {
                $candidates[] = $this->one();
            }

            $candidates = array_values(array_unique($candidates));
            $taken = CouponCode::withoutBrandScope()
                ->where('brand_id', $brandId)
                ->whereIn('code', $candidates)
                ->pluck('code')
                ->all();

            foreach (array_diff($candidates, $taken, $codes) as $code) {
                $codes[] = $code;
            }
        }

        return array_slice($codes, 0, $count);
    }

    private function one(): string
    {
        $last = strlen(self::ALPHABET) - 1;
        $code = '';

        for ($i = 0; $i < self::LENGTH; $i++) {
            $code .= self::ALPHABET[random_int(0, $last)];
        }

        return $code;
    }
}
