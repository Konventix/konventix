<?php

declare(strict_types=1);

namespace Konventix\Compliance\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * The request a confirmed verification link opened, with its statutory
 * deadline as a day.
 */
#[TypeScript]
final class PublicRequestOpenedData extends Data
{
    public function __construct(
        public readonly string $deadline,
    ) {}
}
