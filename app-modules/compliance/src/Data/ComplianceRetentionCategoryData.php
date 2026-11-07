<?php

declare(strict_types=1);

namespace Konventix\Compliance\Data;

use Spatie\LaravelData\Data;

/** A category a module discharges and the clock its listener acts on (#698, #740). */
final class ComplianceRetentionCategoryData extends Data
{
    public function __construct(
        public readonly string $category,
        public readonly string $clockStart,
    ) {}
}
