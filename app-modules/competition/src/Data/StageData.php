<?php

declare(strict_types=1);

namespace Konventix\Competition\Data;

use Konventix\Competition\Enums\StageEntrySource;
use Konventix\Competition\Enums\StageFormat;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * "Add stage" on the competition form (board design §9.3, D-CMP-34).
 * `advanceCount` is how many of the **preceding** stage's standings move
 * on; `AddStage` writes it onto that stage (ruling 2 of the board plan).
 */
#[TypeScript]
final class StageData extends Data
{
    /**
     * @param  array<string, mixed>|null  $settings  the format's own ruleset
     */
    public function __construct(
        public readonly string $name,
        public readonly string $format,
        public readonly StageEntrySource $entrySource,
        public readonly ?int $advanceCount = null,
        public readonly ?array $settings = null,
    ) {}

    /**
     * @return array<string, list<mixed>>
     */
    public static function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:80'],
            'format' => ['required', 'string', 'in:'.implode(',', StageFormat::values())],
            'entrySource' => ['required', 'string', 'in:'.implode(',', StageEntrySource::values())],
            'advanceCount' => ['nullable', 'integer', 'min:2', 'max:4096', 'required_if:entrySource,previous_stage'],
            'settings' => ['nullable', 'array'],
            ...self::settingsRules('settings'),
        ];
    }

    /**
     * The typed per-format settings a stage takes, under `$prefix`: the one
     * rule set for a later stage (`settings.*`) and the first stage on the
     * competition form (`stageSettings.*`, #774).
     *
     * @return array<string, list<string>>
     */
    public static function settingsRules(string $prefix): array
    {
        return [
            $prefix.'.best_of' => ['nullable', 'integer', 'min:1', 'max:99'],
            $prefix.'.total_rounds' => ['nullable', 'integer', 'min:1', 'max:20'],
            $prefix.'.group_size' => ['nullable', 'integer', 'min:2', 'max:64'],
            $prefix.'.group_count' => ['nullable', 'integer', 'min:1', 'max:64'],
            // Swiss (#793, D-CMP-64): late entry up to a round, what a missed round scores.
            $prefix.'.late_entry_until_round' => ['nullable', 'integer', 'min:2', 'max:20'],
            $prefix.'.missed_round_points' => ['nullable', 'numeric', 'in:0,0.5'],
            // Whether a game may end level (the discipline has to allow it as well).
            $prefix.'.allow_draws' => ['nullable', 'boolean'],
        ];
    }
}
