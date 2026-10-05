<?php

declare(strict_types=1);

namespace Konventix\Competition\Data;

use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * `…/{competition}/matches/{match}` (design §10): sides, scores,
 * `scheduled_at` for everyone; the history (§8.6) and report / confirm /
 * dispute only for a member of a side — §8.6 shows the history "to the sides
 * and the desk". `connect` only for a member of a side, like the history
 * (GameOps spec §9.5).
 */
#[TypeScript]
final class MatchPageData extends Data
{
    /**
     * @param  array<int, MatchHistoryRowData>  $history
     */
    public function __construct(
        public readonly EventRefData $event,
        public readonly CompetitionDetailData $competition,
        public readonly BracketMatchData $match,

        /** @var array<int, MatchHistoryRowData> oldest first; empty unless the viewer is on a side */
        #[DataCollectionOf(MatchHistoryRowData::class)]
        public readonly array $history,
        public readonly MatchViewerData $viewer,
        public readonly ?int $pollSeconds,
        public readonly ?MatchConnectData $connect = null,
        /**
         * The match room is bridged to the game's all-chat (0.21.0 spec
         * A4.2): a GameOps session for this match is live (or live and
         * unhealthy) on TMT2 and the viewer can write in the room (a side or
         * the desk, the match pending, scheduled or live). Drives the
         * composer hint "Also shown in the game server"; false for everybody
         * else, so a guest never learns that a session is live.
         */
        public readonly bool $gameChatBridged = false,
    ) {}
}
