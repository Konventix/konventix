<?php

declare(strict_types=1);

namespace Konventix\Admission\Http\Controllers\Api\Concerns;

use Illuminate\Http\Request;
use Konventix\Admission\Models\Checkpoint;
use Konventix\Admission\Models\CheckpointLane;
use Konventix\Admission\Models\EventSummary;
use Konventix\Admission\Queries\CheckpointLanesQuery;
use Konventix\Admission\Queries\DoorCheckpointsQuery;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Query;
use Konventix\Platform\Models\Brand;

/**
 * What the token API's Admission controllers share, and only lookups: the
 * brand of the path (`ResolveApiBrand`, inside the token's console scope) and
 * the event, door and lane below it through the same finder Queries as the
 * console (`Admin\Concerns\ResolvesConsoleRows`). A row of another brand or
 * another event answers 404, never 403; the capability checks are the
 * Queries' and the Actions', never this trait's (ADR-0073). Admission is Core
 * and never module-gated (ADR-0063).
 */
trait ResolvesAdmissionRows
{
    private function brandId(Request $request): string
    {
        /** @var Brand $brand */
        $brand = $request->attributes->get('brand');

        return (string) $brand->getKey();
    }

    /**
     * @param  class-string<Query<EventSummary>>  $query
     */
    private function event(Request $request, ActionDispatcher $dispatcher, string $query, string $event): EventSummary
    {
        $summary = $dispatcher->query($query, [$this->brandId($request)])->where('event_id', $event)->first();

        abort_if($summary === null, 404);

        return $summary;
    }

    private function door(ActionDispatcher $dispatcher, EventSummary $summary, string $checkpoint): Checkpoint
    {
        return $dispatcher->query(DoorCheckpointsQuery::class, $summary)->whereKey($checkpoint)->firstOrFail();
    }

    private function lane(ActionDispatcher $dispatcher, EventSummary $summary, Checkpoint $door, string $lane): CheckpointLane
    {
        return $dispatcher->query(CheckpointLanesQuery::class, $summary)->where('checkpoint_id', $door->id)->whereKey($lane)->firstOrFail();
    }
}
