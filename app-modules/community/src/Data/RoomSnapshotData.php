<?php

declare(strict_types=1);

namespace Konventix\Community\Data;

use Konventix\Community\Enums\RoomReadOnlyReason;
use Konventix\Platform\Rooms\RoomSubjectKind;
use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\LiteralTypeScriptType;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One room as a panel opens it (contract: `GET live/rooms/{kind}/{subject}/messages`
 * without a cursor): the wall's fields — a superset of `ShoutboxWallData`,
 * so the same client code reads both — plus the channel to subscribe to,
 * the viewer's affordances (from the dispatcher), why the composer is shut,
 * who is here and the viewer's own role label.
 */
#[TypeScript]
final class RoomSnapshotData extends Data
{
    /**
     * @param  array<int, array<string, mixed>>  $lines
     * @param  list<ShoutboxPresenceData>  $presence
     */
    public function __construct(
        public readonly string $roomId,
        public readonly string $channel,
        public readonly RoomSubjectKind $kind,
        #[LiteralTypeScriptType('Array<Konventix.Community.Data.ShoutboxLineData | Konventix.Community.Data.ShoutboxTombstoneData>')]
        public readonly array $lines,
        public readonly bool $hasOlder,
        public readonly ?string $notice,
        public readonly ?string $mute,
        public readonly ?int $retryAfterSeconds,
        public readonly int $maxLength,
        public readonly string $syncedAt,
        public readonly bool $canWrite,
        public readonly bool $canModerate,
        public readonly ?RoomReadOnlyReason $readOnlyReason,
        #[DataCollectionOf(ShoutboxPresenceData::class)]
        public readonly array $presence,
        public readonly ?string $viewerRole,
        public readonly ?string $lastReadMessageId = null,
    ) {}
}
