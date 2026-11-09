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
     * @param  array<string, A6RuleData>  $typesA6
     */
    public function __construct(
        public readonly ?bool $labelEnabled,
        public readonly ?bool $crewLabel,
        public readonly array $types = [],
        public readonly ?array $fields = null,
        public readonly A6RuleData $a6 = new A6RuleData,
        public readonly A6RuleData $crewA6 = new A6RuleData,
        /** Ticket type id => the A6 answer for that type. */
        public readonly array $typesA6 = [],
        public readonly bool $hasDocument = false,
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
            'typesA6' => ['nullable', 'array'],
        ] + A6RuleData::rulesFor('a6') + A6RuleData::rulesFor('crewA6') + A6RuleData::rulesFor('typesA6.*') + BadgeFieldRulesData::rules('fields', false);
    }
}
