<?php

declare(strict_types=1);

namespace Konventix\Competition\Data;

use Konventix\Competition\Models\Competition;
use Konventix\Competition\Models\CompetitionMatch;
use Konventix\Platform\Rooms\RoomActivitySummary;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One row of the desk inbox (spec A7.2): which room, what state its
 * subject is in, and its activity — from Community through Platform's
 * `RoomActivity`. `serverResult` is a game-server result waiting for the
 * desk on this match (spec A8), else null.
 */
#[TypeScript]
final class DeskInboxRoomData extends Data
{
    /**
     * @param  list<string>  $sideNames
     */
    public function __construct(
        public readonly string $kind,
        public readonly string $subjectId,
        public readonly ?string $roomId,
        public readonly ?string $bracket,
        public readonly ?int $round,
        public readonly ?int $position,
        public readonly string $state,
        public readonly array $sideNames,
        public readonly ?string $lastLineAt,
        public readonly ?string $preview,
        public readonly int $unread,
        public readonly ?string $lastAuthorRole,
        public readonly bool $waitingForDesk,
        public readonly ?DeskServerResultData $serverResult,
    ) {}

    public static function ofCompetition(Competition $competition, ?RoomActivitySummary $activity): self
    {
        return new self(
            kind: 'competition',
            subjectId: (string) $competition->getKey(),
            roomId: $activity?->roomId,
            bracket: null,
            round: null,
            position: null,
            state: $competition->status->value,
            sideNames: [],
            lastLineAt: $activity?->lastLineAt?->toIso8601String(),
            preview: $activity?->preview,
            unread: $activity->unread ?? 0,
            lastAuthorRole: $activity?->lastAuthorRole,
            waitingForDesk: $activity->waitingForDesk ?? false,
            serverResult: null,
        );
    }

    /**
     * @param  list<string>  $sideNames
     */
    public static function ofMatch(CompetitionMatch $match, array $sideNames, ?RoomActivitySummary $activity, ?DeskServerResultData $serverResult): self
    {
        return new self(
            kind: 'match',
            subjectId: (string) $match->getKey(),
            roomId: $activity?->roomId,
            bracket: $match->bracket,
            round: $match->round,
            position: $match->position,
            state: $match->state->value,
            sideNames: $sideNames,
            lastLineAt: $activity?->lastLineAt?->toIso8601String(),
            preview: $activity?->preview,
            unread: $activity->unread ?? 0,
            lastAuthorRole: $activity?->lastAuthorRole,
            waitingForDesk: $activity->waitingForDesk ?? false,
            serverResult: $serverResult,
        );
    }
}
