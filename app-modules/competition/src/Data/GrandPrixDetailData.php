<?php

declare(strict_types=1);

namespace Konventix\Competition\Data;

use Konventix\Competition\Enums\GrandPrixLobbyMode;
use Konventix\Competition\Enums\GrandPrixResultUnit;
use Konventix\Competition\Models\Stage;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * What the pages need of a Grand Prix stage's ruleset (D-CMP-52..55): the
 * result unit to label the result form, the points table and lobby shape to
 * explain the table, and who advances to mark it.
 */
#[TypeScript]
final class GrandPrixDetailData extends Data
{
    /**
     * @param  list<int>  $pointsTable
     */
    public function __construct(
        public readonly int $lobbySize,
        public readonly int $races,
        public readonly GrandPrixResultUnit $resultUnit,
        public readonly GrandPrixLobbyMode $lobbyMode,
        public readonly array $pointsTable,
        public readonly int $advancePerLobby,
        public readonly int $advanceFill,
    ) {}

    public static function ofStage(Stage $stage): ?self
    {
        if (! $stage->isGrandPrix()) {
            return null;
        }

        $rules = $stage->grandPrixSettings();

        return new self(
            lobbySize: $rules->lobbySize,
            races: $rules->races,
            resultUnit: $rules->resultUnit,
            lobbyMode: $rules->lobbyMode,
            pointsTable: $rules->pointsTable,
            advancePerLobby: $rules->advancePerLobby,
            advanceFill: $rules->advanceFill,
        );
    }
}
