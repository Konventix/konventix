<?php

declare(strict_types=1);

namespace Konventix\Competition\Data;

use Konventix\Competition\Enums\BlockStatus;
use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/** One block (stage) on the board (board design §5.3, §7.2). */
#[TypeScript]
final class BoardBlockData extends Data
{
    /**
     * @param  list<BoardRoundData>  $rounds
     */
    public function __construct(
        public readonly string $stageId,
        public readonly string $name,
        public readonly string $format,
        public readonly int $sequence,
        public readonly bool $isLeaderboard,
        public readonly string $plannedStartsAt,
        public readonly string $plannedEndsAt,
        public readonly string $projectedStartsAt,
        public readonly string $projectedEndsAt,
        public readonly int $driftMinutes,
        public readonly float $mapsPlayed,
        public readonly float $mapsExpected,
        public readonly float $workDone,
        public readonly float $dispersion,
        public readonly ?string $dispersionLeft,
        public readonly ?string $dispersionRight,
        public readonly float $blockingShare,
        public readonly int $entrantsElsewhere,
        public readonly BlockStatus $status,
        public readonly float $calibration,
        public readonly int $entrantCount,
        public readonly BoardPlanData $plan,
        #[DataCollectionOf(BoardRoundData::class)]
        public readonly array $rounds,
        public readonly ?int $leaderboardVerified = null,
        public readonly ?int $leaderboardExpected = null,
    ) {}
}
