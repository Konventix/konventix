<?php

declare(strict_types=1);

namespace Konventix\Competition\Http\Controllers\Concerns;

use Illuminate\Http\Request;
use Konventix\Competition\Models\Competition;
use Konventix\Competition\Models\EventSummary;
use Konventix\Competition\Queries\PublicCompetitionsQuery;
use Konventix\Competition\Queries\PublicEventQuery;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;

/**
 * How the public tournament pages find their rows (design §10; ADR-0015
 * step 4, R27): through `PublicEventQuery` and `PublicCompetitionsQuery`, as
 * the named `competition:public` actor for a visitor (R1) and as the person
 * otherwise. Anything not public is a 404 — a draft competition, an event
 * that is not published, another brand's row.
 */
trait ReadsPublicPages
{
    private function reader(Request $request, ActionDispatcher $dispatcher): ActionDispatcher
    {
        return $request->user() === null ? $dispatcher->as(Actor::system('competition:public')) : $dispatcher;
    }

    private function publicEvent(ActionDispatcher $reader, string $slug): EventSummary
    {
        /** @var EventSummary */
        return $reader->query(PublicEventQuery::class)->where('slug', $slug)->firstOrFail();
    }

    private function publicCompetition(ActionDispatcher $reader, EventSummary $event, string $slug): Competition
    {
        /** @var Competition */
        return $reader->query(PublicCompetitionsQuery::class)
            ->where('event_id', $event->event_id)
            ->where('slug', $slug)
            ->firstOrFail();
    }
}
