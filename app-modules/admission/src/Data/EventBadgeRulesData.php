<?php

declare(strict_types=1);

namespace Konventix\Admission\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * An event's badge rule overrides (#759, D-BDG-16, D-BDG-20). Every value is
 * "inherit" when null: the label for the event, for its crew, for each ticket
 * type (`types`, type id => yes, no or null), and the field table, which is
 * only an override when `fields` is present.
 */
#[TypeScript]
final class EventBadgeRulesData extends Data
{
    /**
     * @param  array<string, bool|null>  $types
     * @param  array<string, array{mode: string, default: bool}>|null  $fields
     */
    public function __construct(
        public readonly ?bool $labelEnabled,
        public readonly ?bool $crewLabel,
        public readonly array $types = [],
        public readonly ?array $fields = null,
    ) {}

    /**
     * @return array<string, list<mixed>>
     */
    public static function rules(): array
    {
        return [
            'labelEnabled' => ['nullable', 'boolean'],
            'crewLabel' => ['nullable', 'boolean'],
            'types' => ['nullable', 'array'],
            'types.*' => ['nullable', 'boolean'],
        ] + BadgeFieldRulesData::rules('fields', false);
    }
}
