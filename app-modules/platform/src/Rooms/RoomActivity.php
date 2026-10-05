<?php

declare(strict_types=1);

namespace Konventix\Platform\Rooms;

/**
 * Activity of rooms whose subjects another module owns (spec A7.2): the
 * module that shows the subjects asks, Community answers — no table read
 * across modules (ADR-0004). Bound by Community; Platform's default answers
 * nothing.
 */
interface RoomActivity
{
    /**
     * @param  list<string>  $subjectIds
     * @return array<string, RoomActivitySummary> keyed by subjectId
     */
    public function summaries(RoomSubjectKind $kind, string $brandId, array $subjectIds, string $viewerUserId): array;
}
