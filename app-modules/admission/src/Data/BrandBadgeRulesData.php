<?php

declare(strict_types=1);

namespace Konventix\Admission\Data;

use Konventix\Admission\Labels\BadgeFieldConfig;
use Konventix\Admission\Models\BadgeRule;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * The brand's badge rules form (#759, D-BDG-16, D-BDG-20): label yes or no
 * for the brand, crew's own yes or no (null inherits the brand's), and the
 * label field table. `configured` says whether the operator ever saved it;
 * until then today's behaviour applies and the form shows the old defaults.
 */
#[TypeScript]
final class BrandBadgeRulesData extends Data
{
    /**
     * @param  array<string, array{mode: string, default: bool}>  $fields
     */
    public function __construct(
        public readonly bool $labelEnabled,
        public readonly ?bool $crewLabel,
        public readonly array $fields,
        public readonly bool $configured = false,
    ) {}

    /**
     * @return array<string, list<mixed>>
     */
    public static function rules(): array
    {
        return [
            'labelEnabled' => ['required', 'boolean'],
            'crewLabel' => ['nullable', 'boolean'],
        ] + BadgeFieldRulesData::rules();
    }

    public static function ofRules(?BadgeRule $brand, ?BadgeRule $crew): self
    {
        return new self(
            labelEnabled: $brand->label_enabled ?? true,
            crewLabel: $crew?->label_enabled,
            fields: $brand?->fields === null ? BadgeFieldConfig::defaults() : BadgeFieldConfig::fromArray($brand->fields)->fields,
            configured: $brand !== null,
        );
    }
}
