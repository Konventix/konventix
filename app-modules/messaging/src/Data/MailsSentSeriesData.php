<?php

declare(strict_types=1);

namespace Konventix\Messaging\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One brand's mails sent per bucket (#504), aligned on the card's
 * `buckets` (zeros included).
 */
#[TypeScript]
final class MailsSentSeriesData extends Data
{
    /**
     * @param  array<int, int>  $values
     */
    public function __construct(
        public readonly string $brandId,
        public readonly string $brandName,
        /** @var array<int, int> */
        public readonly array $values,
    ) {}
}
