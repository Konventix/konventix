<?php

declare(strict_types=1);

namespace Konventix\Registration\Data;

use Konventix\Registration\Models\EntryCondition;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One row of the console's entry-conditions list. `types` is how many
 * registration types demand the condition (the query's `types_count`).
 */
#[TypeScript]
final class EntryConditionRowData extends Data
{
    public function __construct(
        public readonly string $id,
        public readonly string $brandName,
        public readonly string $key,
        public readonly string $name,
        public readonly string $assertionText,
        public readonly string $verification,
        public readonly bool $archived,
        public readonly int $types,
    ) {}

    /**
     * @param  array<string, string>  $brandNames  by brand id
     */
    public static function ofCondition(EntryCondition $condition, array $brandNames): self
    {
        return new self(
            id: (string) $condition->getKey(),
            brandName: $brandNames[$condition->brand_id] ?? $condition->brand_id,
            key: $condition->key,
            name: $condition->name,
            assertionText: $condition->assertion_text,
            verification: $condition->verification->value,
            archived: $condition->isArchived(),
            types: (int) $condition->getAttribute('types_count'),
        );
    }
}
