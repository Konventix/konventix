<?php

declare(strict_types=1);

namespace Konventix\Competition\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * What the game server reported for a disputed match (spec A8), shown to
 * the desk beside the sides' claims as evidence — read-only, never a claim:
 * the score line by slot position, the winner the server named, and when it
 * reported.
 */
#[TypeScript]
final class DeskServerReportData extends Data
{
    /**
     * @param  array<int, int|null>  $scores  slot position => score
     */
    public function __construct(
        public readonly array $scores,
        public readonly ?string $winnerEntrantId,
        public readonly string $reportedAt,
    ) {}
}
