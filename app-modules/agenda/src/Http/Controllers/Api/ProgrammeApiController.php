<?php

declare(strict_types=1);

namespace Konventix\Agenda\Http\Controllers\Api;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Konventix\Agenda\Actions\SaveCompetitionSelection;
use Konventix\Agenda\Actions\SaveLocations;
use Konventix\Agenda\Actions\SaveTracks;
use Konventix\Agenda\Data\CompetitionEntryData;
use Konventix\Agenda\Data\CompetitionSelectionRowData;
use Konventix\Agenda\Data\LocationData;
use Konventix\Agenda\Data\TrackData;
use Konventix\Agenda\Http\Controllers\Api\Concerns\ResolvesAgendaEvent;
use Konventix\Agenda\Models\EventSummary;
use Konventix\Agenda\Models\Location;
use Konventix\Agenda\Models\Track;
use Konventix\Agenda\Queries\CompetitionEntriesQuery;
use Konventix\Agenda\Queries\LocationsQuery;
use Konventix\Agenda\Queries\ProgrammeCompetitionsQuery;
use Konventix\Agenda\Queries\TracksQuery;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Http\Api\Attributes\Endpoint;
use Konventix\Platform\Http\Api\Attributes\Returns;

/**
 * The frame of an event's programme through the token API (#662): its tracks,
 * its places and the competition selection, the console editor's three whole
 * sets (`Admin\AgendaAdminController`) over the same Actions and finder
 * Queries. Each is read and written as a whole: a PUT names every row that
 * should exist afterwards, and what it leaves out is removed (items on a
 * removed track or place stay, without it). Reading and writing take
 * `agenda.manage-agenda`, which is the Query's and the Action's own check.
 *
 * The rules are the Data classes' lifted onto `<set>.*.` like the console,
 * so an error keys to the row it belongs to.
 */
final class ProgrammeApiController
{
    use ResolvesAgendaEvent;

    private const array TRACK = ['id' => 'string', 'name' => 'string', 'position' => 'int'];

    private const array PLACE = ['id' => 'string', 'name' => 'string', 'venueId' => '?string', 'position' => 'int'];

    private const array SELECTION = ['competitionId' => 'string', 'name' => 'string', 'startsAt' => '?string', 'cancelled' => 'bool', 'withdrawn' => 'bool', 'selected' => 'bool', 'trackId' => '?string', 'position' => 'int'];

    #[Endpoint(summary: 'List the tracks (grid columns) of an event\'s programme')]
    #[Returns(shape: [self::TRACK])]
    public function tracks(Request $request, string $event, ActionDispatcher $dispatcher): JsonResponse
    {
        return $this->tracksOf($dispatcher, $this->summary($request, $dispatcher, $event));
    }

    #[Endpoint(summary: 'Replace the whole set of tracks; tracks not named are removed', errors: ['validation_failed'], requestShape: ['tracks' => 'object[]'])]
    #[Returns(shape: [self::TRACK])]
    public function replaceTracks(Request $request, string $event, ActionDispatcher $dispatcher): JsonResponse
    {
        $summary = $this->summary($request, $dispatcher, $event);
        $validated = $request->validate($this->rules('tracks', TrackData::rules()));

        $dispatcher->dispatch(SaveTracks::class, $summary->event_id, $summary->brand_id, array_map(
            static fn (array $track): TrackData => TrackData::from(['id' => null, ...$track]),
            array_values($validated['tracks']),
        ));

        return $this->tracksOf($dispatcher, $summary);
    }

    #[Endpoint(summary: 'List the places of an event\'s programme')]
    #[Returns(shape: [self::PLACE])]
    public function places(Request $request, string $event, ActionDispatcher $dispatcher): JsonResponse
    {
        return $this->placesOf($dispatcher, $this->summary($request, $dispatcher, $event));
    }

    #[Endpoint(summary: 'Replace the whole set of places; places not named are removed', errors: ['validation_failed'], requestShape: ['places' => 'object[]'])]
    #[Returns(shape: [self::PLACE])]
    public function replacePlaces(Request $request, string $event, ActionDispatcher $dispatcher): JsonResponse
    {
        $summary = $this->summary($request, $dispatcher, $event);
        $validated = $request->validate($this->rules('places', LocationData::rules()));

        $dispatcher->dispatch(SaveLocations::class, $summary->event_id, $summary->brand_id, array_map(
            static fn (array $place): LocationData => LocationData::from(['id' => null, 'venueId' => null, ...$place]),
            array_values($validated['places']),
        ));

        return $this->placesOf($dispatcher, $summary);
    }

    #[Endpoint(summary: 'List the event\'s competitions that the programme can show, with the current selection')]
    #[Returns(shape: [self::SELECTION])]
    public function competitionSelection(Request $request, string $event, ActionDispatcher $dispatcher): JsonResponse
    {
        return $this->selectionOf($dispatcher, $this->summary($request, $dispatcher, $event));
    }

    #[Endpoint(summary: 'Replace the whole competition selection; competitions not named are deselected', errors: ['validation_failed'], requestShape: ['competitions' => 'object[]'])]
    #[Returns(shape: [self::SELECTION])]
    public function replaceCompetitionSelection(Request $request, string $event, ActionDispatcher $dispatcher): JsonResponse
    {
        $summary = $this->summary($request, $dispatcher, $event);
        $validated = $request->validate($this->rules('competitions', CompetitionEntryData::rules()));

        $dispatcher->dispatch(SaveCompetitionSelection::class, $summary->event_id, $summary->brand_id, array_map(
            static fn (array $entry): CompetitionEntryData => CompetitionEntryData::from(['trackId' => null, ...$entry]),
            array_values($validated['competitions']),
        ));

        return $this->selectionOf($dispatcher, $summary);
    }

    /**
     * A set's rules with the row's lifted onto `<set>.*.`, the way the console does.
     *
     * @param  array<string, array<int, mixed>>  $rowRules
     * @return array<string, array<int, mixed>>
     */
    private function rules(string $set, array $rowRules): array
    {
        $rules = [$set => ['present', 'array', 'max:500']];

        foreach ($rowRules as $field => $rule) {
            $rules["{$set}.*.{$field}"] = $rule;
        }

        return $rules;
    }

    private function tracksOf(ActionDispatcher $dispatcher, EventSummary $summary): JsonResponse
    {
        return response()->json(['data' => $dispatcher->query(TracksQuery::class, $summary)->get()
            ->map(static fn (Track $track): array => TrackData::fromModel($track)->toArray())->all()]);
    }

    private function placesOf(ActionDispatcher $dispatcher, EventSummary $summary): JsonResponse
    {
        return response()->json(['data' => $dispatcher->query(LocationsQuery::class, $summary)->get()
            ->map(static fn (Location $place): array => LocationData::fromModel($place)->toArray())->all()]);
    }

    private function selectionOf(ActionDispatcher $dispatcher, EventSummary $summary): JsonResponse
    {
        return response()->json(['data' => array_map(
            static fn (CompetitionSelectionRowData $row): array => $row->toArray(),
            CompetitionSelectionRowData::ofRows(
                $dispatcher->query(CompetitionEntriesQuery::class, $summary)->get(),
                $dispatcher->query(ProgrammeCompetitionsQuery::class, $summary)->get(),
            ),
        )]);
    }
}
