<?php

declare(strict_types=1);

namespace Konventix\Competition\Data;

use Konventix\Competition\Enums\NextGameNudge;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One row of the hub's *Nächste Spiele* card (design §10a): one of the
 * viewer's open matches at the running event.
 *
 * `bracket` and `round` rather than a finished label: the card names the
 * round the way the match page's heading does, with the same
 * `sectionLabel()`, so the two cannot drift. `opponentName` is the other
 * side's team name, several joined for a match with more than two sides;
 * null with `awaitingOpponent` while the slot waits on an undecided match,
 * null without it for a bye. `scheduledAt` is an ISO-8601 instant — this
 * module stores match times as instants (§10a "Time"). `connect` is the
 * GameOps server of the match — the viewer's own, so always theirs to see —
 * or null (spec §9.5). `chatUrl` is the match page's chat anchor once both
 * sides are drawn (the match room exists then), null before; `unread` is
 * whether that room holds lines the viewer has not seen (spec A6).
 */
#[TypeScript]
final class NextGameData extends Data
{
    public function __construct(
        public readonly string $matchId,
        public readonly string $competitionName,
        public readonly ?string $bracket,
        public readonly int $round,
        public readonly ?string $opponentName,
        public readonly bool $awaitingOpponent,
        public readonly ?string $scheduledAt,
        public readonly ?NextGameNudge $nudge,
        public readonly string $matchUrl,
        public readonly ?MatchConnectData $connect = null,
        public readonly ?string $chatUrl = null,
        public readonly bool $unread = false,
    ) {}
}
