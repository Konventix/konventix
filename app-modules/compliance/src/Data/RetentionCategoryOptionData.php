<?php

declare(strict_types=1);

namespace Konventix\Compliance\Data;

use Konventix\Compliance\Enums\RetentionClockStart;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * A data category a module discharges (#698), with the clock its listener acts
 * on.
 */
#[TypeScript]
final class RetentionCategoryOptionData extends Data
{
    public function __construct(
        public readonly string $value,
        public readonly RetentionClockStart $clockStart,
    ) {}

    /**
     * @param  array<string, RetentionClockStart>  $categories  `RetentionCategoryRegistry::all()`
     * @return list<array<string, mixed>>
     */
    public static function ofRegistry(array $categories): array
    {
        $rows = [];

        foreach ($categories as $category => $clock) {
            $rows[] = (new self((string) $category, $clock))->toArray();
        }

        return $rows;
    }
}
