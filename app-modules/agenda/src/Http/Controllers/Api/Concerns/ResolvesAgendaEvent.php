<?php

declare(strict_types=1);

namespace Konventix\Agenda\Http\Controllers\Api\Concerns;

use Illuminate\Http\Request;
use Konventix\Agenda\Models\AgendaItem;
use Konventix\Agenda\Models\EventSummary;
use Konventix\Agenda\Providers\AgendaServiceProvider;
use Konventix\Agenda\Queries\AgendaItemsQuery;
use Konventix\Agenda\Queries\EventSummariesQuery;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Modules\ModuleGate;

/**
 * What the token API's Agenda controllers share, and only lookups (#662): the
 * brand of the path (`ResolveApiBrand`), the module gate (a brand with Agenda
 * off is a 403, for reads as for writes), the event and the item below it
 * through the same finder Queries as the console. An event or item of another
 * brand or event is a 404. The capability checks are the Queries' and the
 * Actions', never this trait's (ADR-0073).
 */
trait ResolvesAgendaEvent
{
    private function summary(Request $request, ActionDispatcher $dispatcher, string $event): EventSummary
    {
        /** @var Brand $brand */
        $brand = $request->attributes->get('brand');
        $brandId = (string) $brand->getKey();

        abort_unless(app(ModuleGate::class)->isActiveForBrand(AgendaServiceProvider::moduleName(), $brandId), 403);

        /** @var EventSummary|null $summary */
        $summary = $dispatcher->query(EventSummariesQuery::class, [$brandId])->where('event_id', $event)->first();

        abort_if($summary === null, 404);

        return $summary;
    }

    private function item(ActionDispatcher $dispatcher, EventSummary $summary, string $item): AgendaItem
    {
        /** @var AgendaItem */
        return $dispatcher->query(AgendaItemsQuery::class, $summary)->findOrFail($item);
    }
}
