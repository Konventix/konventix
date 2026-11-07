<?php

declare(strict_types=1);

namespace Konventix\Community\Data;

use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\LiteralTypeScriptType;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One page of a competition or match room's lines for the token API (#737),
 * as the desk reads them (real names beside the handle). `hasMore` says there
 * are older lines for a first page or a `before` page, newer ones for an
 * `after` page. The room's lock state rides along because the desk has no
 * other read for it.
 */
#[TypeScript]
final class RoomLinesData extends Data
{
    /**
     * @param  array<int, mixed>  $lines
     * @param  array<int, ShoutboxTombstoneData>  $removed
     */
    public function __construct(
        public readonly string $roomId,
        public readonly ?string $lockedAt,
        public readonly ?string $lockedReason,
        public readonly ?string $closedAt,
        #[LiteralTypeScriptType('Array<Konventix.Community.Data.ShoutboxLineData | Konventix.Community.Data.ShoutboxTombstoneData>')]
        public readonly array $lines,
        public readonly bool $hasMore,
        #[DataCollectionOf(ShoutboxTombstoneData::class)]
        public readonly array $removed,
        public readonly string $syncedAt,
    ) {}
}
