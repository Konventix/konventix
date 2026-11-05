<?php

declare(strict_types=1);

namespace Konventix\Competition\Http\Controllers\Api;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Konventix\Competition\Actions\SaveCompetitionPrizes;
use Konventix\Competition\Data\CompetitionPrizesApiData;
use Konventix\Competition\Data\CompetitionPrizesInput;
use Konventix\Competition\Data\PrizeRowData;
use Konventix\Competition\Http\Controllers\Api\Concerns\ResolvesPlanningRows;
use Konventix\Competition\Models\Competition;
use Konventix\Competition\Models\CompetitionPrize;
use Konventix\Competition\Queries\CompetitionPrizesQuery;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Http\Api\Attributes\Endpoint;
use Konventix\Platform\Http\Api\Attributes\Returns;

/**
 * A competition's prizes through the token API (#666): the console's prize
 * editor (`Admin\CompetitionPrizesController`) over the same Query and Action.
 * One save replaces the whole ordered list (D-CSP-02): a prize that is not in
 * the body is removed, and in every state, finished and cancelled included.
 */
final class CompetitionPrizesApiController
{
    use ResolvesPlanningRows;

    #[Endpoint(summary: 'Read a competition\'s prizes in display order')]
    #[Returns(data: CompetitionPrizesApiData::class)]
    public function show(Request $request, string $competition, ActionDispatcher $dispatcher): JsonResponse
    {
        return response()->json(['data' => $this->prizes($dispatcher, $this->competition($request, $dispatcher, $competition))->toArray()]);
    }

    #[Endpoint(summary: 'Replace the whole prize list; prizes not named are removed', errors: ['validation_failed'], request: CompetitionPrizesInput::class)]
    #[Returns(data: CompetitionPrizesApiData::class)]
    public function update(Request $request, string $competition, ActionDispatcher $dispatcher): JsonResponse
    {
        $model = $this->competition($request, $dispatcher, $competition);
        $input = CompetitionPrizesInput::validateAndCreate($request->all());

        $dispatcher->dispatch(SaveCompetitionPrizes::class, $model, $input);

        return response()->json(['data' => $this->prizes($dispatcher, $model)->toArray()]);
    }

    private function prizes(ActionDispatcher $dispatcher, Competition $competition): CompetitionPrizesApiData
    {
        return new CompetitionPrizesApiData(array_values($dispatcher->query(CompetitionPrizesQuery::class, $competition)
            ->get()
            ->map(fn (CompetitionPrize $prize): PrizeRowData => PrizeRowData::ofPrize($prize))
            ->all()));
    }
}
