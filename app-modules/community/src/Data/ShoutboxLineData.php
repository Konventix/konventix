<?php

declare(strict_types=1);

namespace Konventix\Community\Data;

use Konventix\Community\Enums\MessageSource;
use Spatie\LaravelData\Data;
use Spatie\LaravelData\Optional;
use Spatie\TypeScriptTransformer\Attributes\LiteralTypeScriptType;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One room line as a participant's browser receives it (design §8) — over
 * the private room channel (`ShoutboxMessagePosted::broadcastWith()`,
 * `RoomLineRecorded::broadcastWith()`) and over HTTP (the room page, the hub
 * card, the reconciliation fetch). One class so that the two paths cannot
 * drift into two shapes.
 *
 * A plain web line in an event room carries exactly the 0.9.0 fields; the
 * optional ones appear only where they say something: `authorRole` in
 * competition and match rooms (`side_a`, `side_b`, `staff`), `source` for
 * game and system lines, `authorLabel` for a game line's in-game name,
 * `systemKind` + `params` for a system line, which the client renders from a
 * closed catalogue (spec A6).
 *
 * `authorUserId` is null for a game or system line: nobody wrote it. `body`
 * is nullable for the broadcast path, where the row is read back after the
 * commit and could in principle be gone, and is null for a system line, which
 * has no text of its own. `authorDisplayName` is null for an account
 * Community has not heard of yet.
 *
 * A **removed** line never takes this shape: it is a `ShoutboxTombstoneData`,
 * which carries neither body nor author (spec §4.2).
 */
#[TypeScript]
final class ShoutboxLineData extends Data
{
    /**
     * @param  array<string, mixed>|Optional|null  $params
     */
    public function __construct(
        public readonly string $id,
        public readonly string $roomId,
        public readonly ?string $authorUserId,
        public readonly ?string $authorDisplayName,
        public readonly ?string $body,
        public readonly string $postedAt,
        public readonly MessageSource|Optional $source = new Optional,
        public readonly string|Optional|null $authorRole = new Optional,
        public readonly string|Optional|null $authorLabel = new Optional,
        public readonly string|Optional|null $systemKind = new Optional,
        #[LiteralTypeScriptType('Record<string, unknown> | null')]
        public readonly array|Optional|null $params = new Optional,
    ) {}
}
