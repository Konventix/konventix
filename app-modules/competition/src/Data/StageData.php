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
            'settings.best_of' => ['nullable', 'integer', 'min:1', 'max:99'],
            'settings.total_rounds' => ['nullable', 'integer', 'min:1', 'max:20'],
            'settings.group_size' => ['nullable', 'integer', 'min:2', 'max:64'],
            'settings.group_count' => ['nullable', 'integer', 'min:1', 'max:64'],
        ];
    }
}
