<?php

declare(strict_types=1);

namespace Konventix\Competition\Data;

use Konventix\Competition\Enums\PauseKind;
use Konventix\Competition\Models\CompetitionPause;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/** A pause band across the board (board design §4.2, §7.2). An Agenda-sourced pause names its item. */
#[TypeScript]
final class BoardPauseData extends Data
{
    public function __construct(
        public readonly string $id,
        public readonly string $label,
        public readonly PauseKind $kind,
        public readonly ?float $slowFactor,
        public readonly string $startsAt,
        public readonly string $endsAt,
        public readonly ?string $agendaItemId,
    ) {}

    public static function ofPause(CompetitionPause $pause): self
    {
        return new self(
            id: $pause->id,
            label: $pause->label,
            kind: $pause->kind,
            slowFactor: $pause->slow_factor === null ? null : (float) $pause->slow_factor,
            startsAt: $pause->starts_at->toIso8601String(),
            endsAt: $pause->ends_at->toIso8601String(),
            agendaItemId: $pause->agenda_item_id,
        );
    }
}
