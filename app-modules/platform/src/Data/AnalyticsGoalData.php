<?php

declare(strict_types=1);

namespace Konventix\Platform\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One funnel goal for the browser to report (#90, D-ANA-02, ADR-0101): a
 * name, public properties and, for a purchase, its revenue. Never an id, a
 * name or an address.
 */
#[TypeScript]
final class AnalyticsGoalData extends Data
{
    /**
     * @param  array<string, string>|null  $props
     */
    public function __construct(
        public readonly string $name,
        public readonly ?array $props = null,
        public readonly ?AnalyticsRevenueData $revenue = null,
    ) {}
}
