<?php

declare(strict_types=1);

namespace Konventix\Competition\Data\Blocks;

use Konventix\Competition\Enums\CompetitionStatus;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * A competition a Competition block editor may point at: its name, the event
 * it runs at, its lifecycle state (a draft renders nothing, and the editor
 * says so) and whether its event is publicly listed.
 */
#[TypeScript]
final class CompetitionBlockCompetitionOptionData extends Data
{
    public function __construct(
        public readonly string $id,
        public readonly string $name,
        public readonly string $eventId,
        public readonly ?string $eventName,
        public readonly CompetitionStatus $status,
        public readonly bool $listed,
    ) {}
}
