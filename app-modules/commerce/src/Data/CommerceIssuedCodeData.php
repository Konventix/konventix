<?php

declare(strict_types=1);

namespace Konventix\Commerce\Data;

use Konventix\Commerce\Models\CouponCode;
use Spatie\LaravelData\Data;

/** One code a token's issue call generated or added (the answer to `POST .../codes`). */
final class CommerceIssuedCodeData extends Data
{
    public function __construct(
        public readonly string $id,
        public readonly string $code,
        public readonly ?int $maxUses,
    ) {}

    /**
     * @param  iterable<CouponCode>  $codes
     * @return list<self>
     */
    public static function ofCodes(iterable $codes): array
    {
        $rows = [];

        foreach ($codes as $code) {
            $rows[] = new self((string) $code->getKey(), $code->code, $code->max_uses);
        }

        return $rows;
    }
}
