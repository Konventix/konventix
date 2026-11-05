<?php

declare(strict_types=1);

namespace Konventix\Sponsoring\Support;

use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Sponsoring\Models\CompetitionSummary;
use Konventix\Sponsoring\Models\EventSummary;
use Konventix\Sponsoring\Models\Sponsor;
use Konventix\Sponsoring\Queries\CompetitionSummariesQuery;
use Konventix\Sponsoring\Queries\EventSummariesQuery;
use Konventix\Sponsoring\Queries\SponsorsQuery;

/**
 * The finders both Sponsoring surfaces share: the operator console
 * (`ScopesToOperator`) and the token API (`Api\ResolvesSponsoringRows`) load
 * a sponsor, an event or a competition through here, so "a row of another
 * brand does not exist" is decided in one place.
 *
 * Each lookup goes through a Query (the capability, ADR-0015 "Reads") narrowed
 * to the brands the caller passes, and a miss is a 404 that never says whether
 * the row exists elsewhere. Events and competitions are found in Sponsoring's
 * own read models, never in Event's or Competition's tables (ADR-0004). What
 * the caller still owes is the module gate for the brand (the console and the
 * API answer it differently).
 */
final readonly class SponsoringRows
{
    public function __construct(private ActionDispatcher $dispatcher) {}

    /**
     * @param  list<string>  $brandIds
     */
    public function sponsor(array $brandIds, string $sponsor): Sponsor
    {
        /** @var Sponsor|null $model */
        $model = $this->dispatcher->query(SponsorsQuery::class, $brandIds)->find($sponsor);

        abort_if($model === null, 404);

        return $model;
    }

    /**
     * @param  list<string>  $brandIds
     */
    public function event(array $brandIds, string $event): EventSummary
    {
        /** @var EventSummary|null $summary */
        $summary = $this->dispatcher->query(EventSummariesQuery::class, $brandIds)
            ->where('event_id', $event)
            ->first();

        abort_if($summary === null, 404);

        return $summary;
    }

    /**
     * @param  list<string>  $brandIds
     */
    public function competition(array $brandIds, string $competition): CompetitionSummary
    {
        /** @var CompetitionSummary|null $summary */
        $summary = $this->dispatcher->query(CompetitionSummariesQuery::class, $brandIds)
            ->where('competition_id', $competition)
            ->first();

        abort_if($summary === null, 404);

        return $summary;
    }
}
