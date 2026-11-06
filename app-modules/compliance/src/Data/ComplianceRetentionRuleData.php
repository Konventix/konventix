<?php

declare(strict_types=1);

namespace Konventix\Compliance\Data;

use Konventix\Compliance\Enums\RetentionClockStart;
use Konventix\Compliance\Models\RetentionRule;
use Spatie\LaravelData\Data;

/**
 * A retention rule as the token API answers it (#740). `brand` is the brand's
 * slug, null for an operator-wide rule. `currentCutoff` is what the next
 * sweep would use for a record-age rule; an event-scoped rule has one cutoff
 * per event, so it is null there.
 */
final class ComplianceRetentionRuleData extends Data
{
    public function __construct(
        public readonly string $id,
        public readonly string $dataCategory,
        public readonly int $retentionMonths,
        public readonly string $clockStart,
        public readonly ?string $description,
        public readonly bool $active,
        public readonly ?string $brand,
        public readonly ?string $currentCutoff,
    ) {}

    public static function ofModel(RetentionRule $rule, ?string $brandSlug): self
    {
        return new self(
            id: (string) $rule->getKey(),
            dataCategory: $rule->data_category,
            retentionMonths: $rule->retention_months,
            clockStart: $rule->clock_start->value,
            description: $rule->description,
            active: $rule->active,
            brand: $brandSlug,
            currentCutoff: $rule->clock_start === RetentionClockStart::RecordAge
                ? now()->subMonths($rule->retention_months)->toDateString()
                : null,
        );
    }
}
