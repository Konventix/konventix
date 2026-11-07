<?php

declare(strict_types=1);

namespace Konventix\Compliance\Data;

use Konventix\Compliance\Enums\RetentionClockStart;
use Konventix\Compliance\Models\RetentionRule;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One retention rule on the console's list. A null brand is the operator-wide
 * rule, not a missing one; `currentCutoff` is what the next sweep would use,
 * and only record-age rules have one: an event-scoped rule has a cutoff per
 * event, shown as the clock count instead.
 */
#[TypeScript]
final class RetentionRuleRowData extends Data
{
    public function __construct(
        public readonly string $id,
        public readonly string $dataCategory,
        public readonly int $retentionMonths,
        public readonly RetentionClockStart $clockStart,
        public readonly ?string $description,
        public readonly bool $active,
        public readonly ?string $brandName,
        public readonly ?string $brandId,
        public readonly ?string $currentCutoff,
    ) {}

    /**
     * @param  iterable<RetentionRule>  $rules
     * @param  array<string, string>  $brandNames  brand names by id
     * @return list<array<string, mixed>>
     */
    public static function ofRules(iterable $rules, array $brandNames): array
    {
        $rows = [];

        foreach ($rules as $rule) {
            $rows[] = (new self(
                (string) $rule->getKey(),
                $rule->data_category,
                $rule->retention_months,
                $rule->clock_start,
                $rule->description,
                $rule->active,
                $rule->brand_id === null ? null : ($brandNames[$rule->brand_id] ?? $rule->brand_id),
                $rule->brand_id,
                $rule->clock_start === RetentionClockStart::RecordAge
                    ? now()->subMonths($rule->retention_months)->toDateString()
                    : null,
            ))->toArray();
        }

        return $rows;
    }
}
