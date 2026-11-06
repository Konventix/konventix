<?php

declare(strict_types=1);

namespace Konventix\GameOps\Http\Controllers\Api;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Konventix\GameOps\Actions\RetireGame;
use Konventix\GameOps\Actions\SaveGame;
use Konventix\GameOps\Data\GameEditData;
use Konventix\GameOps\Data\GameInput;
use Konventix\GameOps\Data\GameRowData;
use Konventix\GameOps\Http\Controllers\Api\Concerns\ResolvesGameRows;
use Konventix\GameOps\Models\Game;
use Konventix\GameOps\Queries\GamesQuery;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Http\Api\Attributes\Endpoint;
use Konventix\Platform\Http\Api\Attributes\Returns;
use Konventix\Platform\Http\Api\ListEnvelope;

/**
 * A brand's game catalogue through the token API (#686): the console's games
 * list and editor (`Admin\GameAdminController`) over the same Query and
 * Actions, all under `game-ops.manage-catalogue`. A controller here only
 * dispatches and maps.
 *
 * The catalogue only, on purpose: connections hold secrets and servers and
 * sessions spend real servers, so none of them is here. A save replaces the
 * game: a mode left out is deleted (refused while a match session uses it), a
 * saved mode keeps its key. Saving announces the game to Competition
 * (`GameCatalogued`, or `GameRetired` for an inactive one), which refreshes its
 * discipline picker, after the commit.
 */
final class GameApiController
{
    use ResolvesGameRows;

    #[Endpoint(summary: 'List the brand\'s games by name, with their mode count')]
    #[Returns(list: true, data: GameRowData::class)]
    public function index(Request $request, ActionDispatcher $dispatcher): JsonResponse
    {
        $brand = $this->brand($request);

        $page = $dispatcher->query(GamesQuery::class, [(string) $brand->getKey()])
            ->orderBy('name')
            ->orderBy('id')
            ->cursorPaginate(max(1, min((int) $request->query('limit', 50), 200)));

        return ListEnvelope::from($page, fn (Game $game): array => GameRowData::ofModel($game, [(string) $brand->getKey() => $brand->name])->toArray());
    }

    #[Endpoint(summary: 'Read a game with its modes')]
    #[Returns(data: GameEditData::class)]
    public function show(Request $request, string $game, ActionDispatcher $dispatcher): JsonResponse
    {
        return $this->answer($this->brand($request)->name, $this->game($request, $dispatcher, $game));
    }

    #[Endpoint(summary: 'Create a game, with its modes', errors: ['validation_failed'], request: GameInput::class)]
    #[Returns(data: GameEditData::class, status: 201)]
    public function store(Request $request, ActionDispatcher $dispatcher): JsonResponse
    {
        $brand = $this->brand($request);
        $input = GameInput::validateAndCreate($request->all());

        /** @var Game $game */
        $game = $dispatcher->dispatch(SaveGame::class, (string) $brand->getKey(), $input);

        return $this->answer($brand->name, $game, 201);
    }

    #[Endpoint(summary: 'Replace a game: its name, slug, engine, icon, active flag and modes; a mode left out is deleted', errors: ['validation_failed'], request: GameInput::class)]
    #[Returns(data: GameEditData::class)]
    public function update(Request $request, string $game, ActionDispatcher $dispatcher): JsonResponse
    {
        $model = $this->game($request, $dispatcher, $game);
        $input = GameInput::validateAndCreate($request->all());

        /** @var Game $saved */
        $saved = $dispatcher->dispatch(SaveGame::class, $model->brand_id, $input, $model);

        return $this->answer($this->brand($request)->name, $saved);
    }

    #[Endpoint(summary: 'Take a game out of the picker; nothing is deleted and a later save with isActive true brings it back')]
    #[Returns(data: GameEditData::class)]
    public function retire(Request $request, string $game, ActionDispatcher $dispatcher): JsonResponse
    {
        $model = $this->game($request, $dispatcher, $game);

        $dispatcher->dispatch(RetireGame::class, $model);

        return $this->answer($this->brand($request)->name, $model->refresh());
    }

    private function answer(string $brandName, Game $game, int $status = 200): JsonResponse
    {
        return response()->json(['data' => GameEditData::ofModel($game, $brandName)->toArray()], $status);
    }
}
