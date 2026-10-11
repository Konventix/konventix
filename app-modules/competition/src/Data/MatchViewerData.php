<?php

declare(strict_types=1);

namespace Konventix\Competition\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * The signed-in person's relation to a match (design §8.2, §10): which slot
 * their team plays in, the two claims filed so far, and which of report,
 * confirm and dispute the page offers them. The Actions decide again.
 */
#[TypeScript]
final class MatchViewerData extends Data
{
    /**
     * @param  array<int, int|null>|null  $ownReport  slot position => score
     * @param  array<int, int|null>|null  $opposingReport  slot position => score
     * @param  array<int, int|null>|null  $serverReport  the game server's pending result, slot position => score (spec A8)
     */
    public function __construct(
        /** The viewer's slot, null when they are not on a side. */
        public readonly ?int $position,
        public readonly ?array $ownReport,
        public readonly ?array $opposingReport,
        public readonly bool $canReport,
        public readonly bool $canConfirm,
        public readonly bool $canDispute,
        public readonly bool $canStart = false,
        /** The viewer's side's entrant, null when they are not on a side: what the proof upload names (#322). */
        public readonly ?string $entrantId = null,
        public readonly ?array $serverReport = null,
        public readonly bool $serverReportConfirmedByYou = false,
        public readonly bool $canConfirmServer = false,
        /** The pending game-server result is the desk's to confirm now (spec A8): the sides may dispute it or report their own. */
        public readonly bool $serverReportWithDesk = false,
        /** The team the game server named as winner, null when it named none: a tied knockout score is settled by it, so the sides see it before they confirm (review S3b). */
        public readonly ?string $serverReportWinnerName = null,
    ) {}
}
