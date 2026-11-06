<?php

declare(strict_types=1);

namespace Konventix\Commerce\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One audience row of {@see CouponEditorData}: the rule and the event it names,
 * with the event's label (`null` once the directory can no longer name it).
 */
#[TypeScript]
final class CouponEditorAudienceData extends Data
{
    public function __construct(
        public readonly string $rule,
        public readonly string $eventId,
        public readonly ?string $label,
    ) {}
}
