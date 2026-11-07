<?php

declare(strict_types=1);

namespace Konventix\Commerce\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One target row of {@see CouponEditorData}: what the coupon applies to,
 * with the label the directory gives it (`null` once it can no longer name it).
 */
#[TypeScript]
final class CouponEditorTargetData extends Data
{
    public function __construct(
        public readonly string $kind,
        public readonly string $targetId,
        public readonly ?string $label,
    ) {}
}
