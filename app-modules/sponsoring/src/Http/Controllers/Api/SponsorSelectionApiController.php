<?php

declare(strict_types=1);

namespace Konventix\Sponsoring\Http\Controllers\Api;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Http\Api\Attributes\Endpoint;
use Konventix\Platform\Http\Api\Attributes\Returns;
use Konventix\Platform\Media\MediaLibrary;
use Konventix\Sponsoring\Actions\SyncCompetitionSponsors;
use Konventix\Sponsoring\Actions\SyncEventSponsors;
use Konventix\Sponsoring\Data\EventSponsorSelectionInput;
use Konventix\Sponsoring\Data\SponsorSelectionData;
use Konventix\Sponsoring\Http\Controllers\Api\Concerns\ResolvesSponsoringRows;
use Konventix\Sponsoring\Models\CompetitionSummary;
use Konventix\Sponsoring\Models\EventSummary;
use Konventix\Sponsoring\Queries\BrandSponsorsQuery;
use Konventix\Sponsoring\Queries\CompetitionSponsorSelectionQuery;
use Konventix\Sponsoring\Queries\EventSponsorSelectionQuery;

/**
 * The sponsors an event and a competition show (#664): Event › Sponsors and
 * Competition › Sponsors of the console (`Admin\EventSponsorsController`,
 * `Admin\CompetitionSponsorsController`) over the same Queries and Actions,
 * under `sponsoring.select-event-sponsors`.
 *
 * A selection is saved whole: the ids sent, in that order, replace the
 * previous selection, and a sponsor not named is dropped from it (the
 * sponsor itself stays). The event and the competition come from Sponsoring's
 * own read models, so this module never reads Event's or Competition's
 * tables (ADR-0004); one that was never projected is a 404.
 */
final class SponsorSelectionApiController
{
    use ResolvesSponsoringRows;

    #[Endpoint(summary: 'Show the sponsors chosen for an event, in order, and the brand\'s sponsors to choose from')]
    #[Returns(data: SponsorSelectionData::class)]
    public function event(Request $request, string $event, ActionDispatcher $dispatcher, MediaLibrary $library): JsonResponse
    {
        $summary = $this->rows($dispatcher)->event([$this->brandId($request)], $event);

        return $this->eventAnswer($summary, $dispatcher, $library);
    }

    #[Endpoint(summary: 'Replace the sponsors chosen for an event: the ids sent, in that order; any sponsor not named is removed from the selection', errors: ['validation_failed'], request: EventSponsorSelectionInput::class)]
    #[Returns(data: SponsorSelectionData::class)]
    public function setEvent(Request $request, string $event, ActionDispatcher $dispatcher, MediaLibrary $library): JsonResponse
    {
        $summary = $this->rows($dispatcher)->event([$this->brandId($request)], $event);
        $input = EventSponsorSelectionInput::validateAndCreate($request->all());

        $dispatcher->dispatch(SyncEventSponsors::class, $summary, $input->sponsorIds);

        return $this->eventAnswer($summary, $dispatcher, $library);
    }

    #[Endpoint(summary: 'Show the sponsors chosen for a competition, in order, and the brand\'s sponsors to choose from')]
    #[Returns(data: SponsorSelectionData::class)]
    public function competition(Request $request, string $competition, ActionDispatcher $dispatcher, MediaLibrary $library): JsonResponse
    {
        $summary = $this->rows($dispatcher)->competition([$this->brandId($request)], $competition);

        return $this->competitionAnswer($summary, $dispatcher, $library);
    }

    #[Endpoint(summary: 'Replace the sponsors chosen for a competition: the ids sent, in that order; any sponsor not named is removed from the selection', errors: ['validation_failed'], request: EventSponsorSelectionInput::class)]
    #[Returns(data: SponsorSelectionData::class)]
    public function setCompetition(Request $request, string $competition, ActionDispatcher $dispatcher, MediaLibrary $library): JsonResponse
    {
        $summary = $this->rows($dispatcher)->competition([$this->brandId($request)], $competition);
        $input = EventSponsorSelectionInput::validateAndCreate($request->all());

        $dispatcher->dispatch(SyncCompetitionSponsors::class, $summary, $input->sponsorIds);

        return $this->competitionAnswer($summary, $dispatcher, $library);
    }

    private function eventAnswer(EventSummary $summary, ActionDispatcher $dispatcher, MediaLibrary $library): JsonResponse
    {
        /** @var list<string> $selected */
        $selected = $dispatcher->query(EventSponsorSelectionQuery::class, $summary)->pluck('sponsor_id')->map(strval(...))->all();

        return response()->json(['data' => SponsorSelectionData::of($selected, $dispatcher->query(BrandSponsorsQuery::class, $summary->brand_id)->get(), $library)->toArray()]);
    }

    private function competitionAnswer(CompetitionSummary $summary, ActionDispatcher $dispatcher, MediaLibrary $library): JsonResponse
    {
        /** @var list<string> $selected */
        $selected = $dispatcher->query(CompetitionSponsorSelectionQuery::class, $summary)->pluck('sponsor_id')->map(strval(...))->all();

        return response()->json(['data' => SponsorSelectionData::of($selected, $dispatcher->query(BrandSponsorsQuery::class, $summary->brand_id)->get(), $library)->toArray()]);
    }
}
