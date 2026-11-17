<?php

declare(strict_types=1);

namespace Konventix\Competition\Data;

use Konventix\Competition\Enums\CompetitionStatus;
use Konventix\Competition\Enums\SlackState;
use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/** One competition row on the board (board design §5.3, §7.2). `deadline` is `must_finish_by`, else the event's end. */
#[TypeScript]
final class BoardRowData extends Data
{
    /**
     * @param  list<BoardPhaseData>  $phases
     * @param  list<BoardBlockData>  $blocks
     */
    public function __construct(
        public readonly string $competitionId,
        public readonly string $name,
        public readonly string $slug,
        public readonly string $disciplineName,
        public readonly CompetitionStatus $status,
        public readonly ?string $signupOpensAt,
        public readonly ?string $signupClosesAt,
        public readonly ?string $startsAt,
        public readonly ?string $mustFinishBy,
        public readonly ?string $deadline,
        public readonly ?string $plannedEndsAt,
        public readonly ?string $projectedEndsAt,
        public readonly ?int $slackMinutes,
        public readonly ?SlackState $slackState,
        public readonly bool $stalled,
        #[DataCollectionOf(BoardPhaseData::class)]
        public readonly array $phases,
        #[DataCollectionOf(BoardBlockData::class)]
        public readonly array $blocks,
    ) {}
}
