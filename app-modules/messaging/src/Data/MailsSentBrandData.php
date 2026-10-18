<?php

declare(strict_types=1);

namespace Konventix\Messaging\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/** One brand's total of mails sent in the period (#504, the breakdown). */
#[TypeScript]
final class MailsSentBrandData extends Data
{
    public function __construct(
        public readonly string $brandId,
        public readonly string $brandName,
        public readonly int $sent,
    ) {}
}
