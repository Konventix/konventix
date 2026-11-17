<?php

declare(strict_types=1);

namespace Konventix\Competition\Http\Controllers\Api;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Konventix\Competition\Actions\AddEntrant;
use Konventix\Competition\Console\EntrantsPageReader;
use Konventix\Competition\Data\CompetitionEntrantApiData;
use Konventix\Competition\Data\CompetitionEntrantInput;
use Konventix\Competition\Data\CompetitionEntrantsApiData;
use Konventix\Competition\Exceptions\CompetitionEntryException;
use Konventix\Competition\Http\Controllers\Api\Concerns\ResolvesPlanningRows;
use Konventix\Competition\Models\Entrant;
use Konventix\Competition\Support\DeskRefusal;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Http\Api\Attributes\Endpoint;
use Konventix\Platform\Http\Api\Attributes\Returns;

/**
 * A competition's field through the token API (#687): the console's roster page
 * (`Admin\EntrantAdminController`) over the same reader and the same Action,
 * and only the two things around planning. The withdraw, decline, disqualify
 * and fill-up of the desk and the team edits stay on the console, because they
 * notify people and forfeit matches.
 *
 * The read takes `competition.view-competitions` through the console's
 * competition finder, like the console page. It is personal data (the names of
 * the players), so the route is audited as such.
 *
 * "Add an entry" is `AddEntrant` (`competition.manage-entrants`), the organizer
 * entering a person who holds a ticket in their own name (#680). **It tells the
 * person** (`competition.entry-confirmed`, mail or push by their preference),
 * so it has no MCP tool: a script that calls it sends a message to a real
 * person. Every rule of the self-service entry holds because it is the same
 * code; a refusal is a 422 on `entrant` with the console's sentence, and
 * nothing is written, sent or audited.
 */
final class EntrantApiController
{
    use ResolvesPlanningRows;

    #[Endpoint(summary: 'List a competition\'s entries with their rosters, oldest first')]
    #[Returns(data: CompetitionEntrantsApiData::class)]
    public function index(Request $request, string $competition, ActionDispatcher $dispatcher, EntrantsPageReader $reader): JsonResponse
    {
        $model = $this->competition($request, $dispatcher, $competition);

        return response()->json(['data' => CompetitionEntrantsApiData::ofRows($reader->props($model)['entrants'])->toArray()]);
    }

    #[Endpoint(summary: 'Enter a person who holds a ticket in their own name, solo or as captain of a new team; the person is told. Also on a running Swiss stage, as a single player, while its late_entry_until_round allows it (they play from the next unpaired round)', errors: ['validation_failed'], request: CompetitionEntrantInput::class)]
    #[Returns(data: CompetitionEntrantApiData::class, status: 201)]
    public function store(Request $request, string $competition, ActionDispatcher $dispatcher, EntrantsPageReader $reader): JsonResponse
    {
        $model = $this->competition($request, $dispatcher, $competition);
        $input = CompetitionEntrantInput::validateAndCreate($request->all());

        try {
            /** @var Entrant $entrant */
            $entrant = $dispatcher->dispatch(AddEntrant::class, $model, $input->userId, $input->name);
        } catch (CompetitionEntryException $e) {
            throw DeskRefusal::of($e, deskWording: true);
        }

        $row = collect($reader->props($model)['entrants'])->firstWhere('id', (string) $entrant->getKey());

        return response()->json(['data' => CompetitionEntrantApiData::ofRow($row)->toArray()], 201);
    }
}
