<?php

declare(strict_types=1);

namespace Konventix\Competition\Data;

use Konventix\Competition\Models\Stage;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/** One stage in the competition form's stage list (board design §9.3). */
#[TypeScript]
final class StageRowData extends Data
{
    public function __construct(
        public readonly string $id,
        public readonly string $name,
        public readonly string $format,
        public readonly int $sequence,
        public readonly string $entrySource,
        public readonly ?int $advanceCount,
        public readonly bool $generated,
        /** Anything has run on it (`Stage::hasStarted()`): drawn, or holding results; the editor is offered on a later stage that has not. */
        public readonly bool $started,
        /** @var array<string, mixed>|null */
        public readonly ?array $settings,
    ) {}

    public static function ofStage(Stage $stage): self
    {
        return new self(
            id: $stage->id,
            name: $stage->name,
            format: $stage->format,
            sequence: $stage->sequence,
            entrySource: $stage->entry_source->value,
            advanceCount: $stage->advance_count,
            generated: $stage->isGenerated(),
            started: $stage->hasStarted(),
            settings: $stage->settings,
        );
    }
}
