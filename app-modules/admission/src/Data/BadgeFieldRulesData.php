<?php

declare(strict_types=1);

namespace Konventix\Admission\Data;

use Konventix\Admission\Labels\BadgeFieldConfig;

/**
 * Validation shared by the forms that post a label field table (#759,
 * D-BDG-20): every field has a mode (always, choice, never) and a default for
 * the visitor's choice.
 */
final class BadgeFieldRulesData
{
    /**
     * @return array<string, list<mixed>>
     */
    public static function rules(string $prefix = 'fields', bool $required = true): array
    {
        $rules = [$prefix => [$required ? 'required' : 'nullable', 'array']];

        foreach (BadgeFieldConfig::KEYS as $key) {
            $rules["{$prefix}.{$key}"] = [$required ? 'required' : 'nullable', 'array'];
            $rules["{$prefix}.{$key}.mode"] = [$required ? 'required' : 'required_with:'."{$prefix}.{$key}", 'string', 'in:'.implode(',', BadgeFieldConfig::MODES)];
            $rules["{$prefix}.{$key}.default"] = ['required_with:'."{$prefix}.{$key}", 'boolean'];
        }

        return $rules;
    }

    /**
     * A posted table in storage shape, every key present.
     *
     * @param  array<string, mixed>  $posted
     * @return array<string, array{mode: string, default: bool}>
     */
    public static function normalize(array $posted): array
    {
        return BadgeFieldConfig::fromArray($posted)->fields;
    }
}
