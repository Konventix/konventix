<?php

declare(strict_types=1);

namespace Konventix\Community\Metrics;

use Konventix\Community\Enums\MessageSource;
use Konventix\Platform\Observability\Metrics;
use Konventix\Platform\Rooms\RoomSubjectKind;

/**
 * The one recorder behind `community_room_lines_total{kind,source}` (ADR-0059,
 * S15-10): every line a room stores is counted here, by the Action that
 * stored it, after its commit — `PostMessage` (web), `RecordSystemLine`
 * (system) and slice 4's `RecordGameLine` (game). A redelivered line is not
 * stored and so is not counted.
 *
 * `kind` is the room's subject kind and `source` the line's: two closed sets,
 * no ids (`.ai/rules/observability.md`). `Metrics` reports a storage failure
 * instead of propagating it, so this needs no try/catch.
 */
final class RoomLineMetrics
{
    public static function count(RoomSubjectKind $kind, MessageSource $source): void
    {
        app(Metrics::class)->increment('community_room_lines_total', [
            'kind' => $kind->value,
            'source' => $source->value,
        ]);
    }
}
