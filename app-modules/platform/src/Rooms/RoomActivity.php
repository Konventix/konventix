<?php

declare(strict_types=1);

namespace Konventix\Platform\Rooms;

/**
 * Activity of rooms whose subjects another module owns (spec A7.2): the
 * module that shows the subjects asks, Community answers — no table read
 * across modules (ADR-0004). Bound by Community; Platform's default answers
 * nothing.
 *
 * **The caller owns access.** The answer is not filtered by who may read
 * which room: it carries an excerpt of the newest line. A caller passes
 * only subjects `$viewerUserId` may read (a participant surface) or
 * moderate (the desk) by the subject module's own rule — Next games passes
 * only the matches the viewer's own active entrants play — never ids taken
 * from a request.
 */
interface RoomActivity
{
    /**
     * @param  list<string>  $subjectIds
     * @return array<string, RoomActivitySummary> keyed by subjectId
     */
    public function summaries(RoomSubjectKind $kind, string $brandId, array $subjectIds, string $viewerUserId): array;
}
