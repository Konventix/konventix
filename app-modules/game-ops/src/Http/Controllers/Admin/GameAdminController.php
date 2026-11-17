<?php

declare(strict_types=1);

namespace Konventix\GameOps\Http\Controllers\Admin;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Konventix\GameOps\Actions\RetireGame;
use Konventix\GameOps\Actions\SaveGame;
use Konventix\GameOps\Data\GameEditData;
use Konventix\GameOps\Data\GameEngineOptionData;
use Konventix\GameOps\Data\GameInput;
use Konventix\GameOps\Data\GameRowData;
use Konventix\GameOps\Data\ProvisioningOptionData;
use Konventix\GameOps\Http\Controllers\Admin\Concerns\ScopesToOperator;
use Konventix\GameOps\Models\Game;
use Konventix\GameOps\Queries\GamesQuery;
use Konventix\GameOps\Servers\TemplateCatalog;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Http\Concerns\HasDataTableQuery;
use Konventix\Platform\Media\MediaLibrary;
use Konventix\Platform\Operators\ConsoleScope;
use Konventix\Platform\Operators\ConsoleSelectionClass;
use Konventix\Platform\Operators\SelectionClass;
use Konventix\Platform\Rules\VisibleBrand;

/**
 * Operator console: a brand's game catalogue (design §11 "Games").
 *
 * Dispatcher-only (D-GOP-15): reads go through `GamesQuery`, whose
 * capability is the page's; writes through `SaveGame` and `RetireGame`,
 * whose capability and row rule (`AuthorizesBrandRows`) are checked by the
 * dispatcher. Nothing here checks a gate or touches a model's query builder
 * itself — the architecture test reads this file for exactly that.
 */
#[ConsoleSelectionClass(SelectionClass::BrandBound)]
final class GameAdminController
{
    use HasDataTableQuery;
    use ScopesToOperator;

    public function index(Request $request, ActionDispatcher $dispatcher, ConsoleScope $scope): Response
    {
        $brandIds = $this->operatorBrandIds();
        $games = $dispatcher->query(GamesQuery::class, $brandIds);

        // After the capability: a person without it is told 403, not 404.
        abort_if($brandIds === [], 404);

        $perPage = $this->resolvePerPage($request);
        $sort = $this->resolveSort($request, allowedSorts: ['name', 'slug', 'created_at'], default: 'name');
        $brand = $this->resolveBrandFilter($request);
        $brandNames = $scope->brandNames();

        $page = $games
            ->when($brand !== null, fn ($query) => $query->forBrand($brand))
            ->when($request->filled('search'), function ($query) use ($request): void {
                $term = '%'.addcslashes($request->string('search')->trim()->toString(), '\\%_').'%';

                $query->where(fn ($inner) => $inner->where('name', 'ilike', $term)->orWhere('slug', 'ilike', $term));
            })
            ->orderBy($sort['column'], $sort['direction'])
            ->orderBy('id')
            ->paginate($perPage)
            ->withQueryString();

        return Inertia::render('admin/game-ops/games/Index', [
            'games' => $page->through(fn (Game $game): array => GameRowData::ofModel($game, $brandNames)->toArray()),
            'brands' => $this->operatorBrandOptions(),
            'engines' => GameEngineOptionData::ofCases(),
            'filters' => $this->currentFilters($request, $sort, $perPage, ['brand' => $brand]),
        ]);
    }

    public function store(Request $request, ActionDispatcher $dispatcher): RedirectResponse
    {
        $brandId = $request->validate(['brand_id' => ['required', 'ulid', new VisibleBrand]])['brand_id'];
        $this->ensureOperatorOwnsBrand($brandId);

        // The dialog asks for what a game *is*; modes are the editor's.
        $game = $dispatcher->dispatch(SaveGame::class, $brandId, GameInput::validateAndCreate([...$request->all(), 'modes' => []]));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Game created.')]);

        return to_route('admin.game-ops.games.edit', $game->getKey());
    }

    public function edit(string $game, ActionDispatcher $dispatcher, ConsoleScope $scope, MediaLibrary $library): Response
    {
        $model = $this->findGame($dispatcher, $game);

        return Inertia::render('admin/game-ops/games/Edit', [
            'game' => GameEditData::ofModel($model, $scope->brandNames()[$model->brand_id] ?? '—')->toArray(),
            'engines' => GameEngineOptionData::ofCases(),
            'provisionings' => ProvisioningOptionData::ofCases(),
            'media' => $library->pickableImages($model->brand_id),
            // The brand's live Spawnpoint templates for the mode picker, asked
            // after the page is up; null when Spawnpoint is not there.
            'templates' => Inertia::optional(fn (): ?array => app(TemplateCatalog::class)->forBrand($model->brand_id)),
            'can' => [
                'retire' => $model->is_active && $dispatcher->can(RetireGame::class, $model),
            ],
        ]);
    }

    public function update(Request $request, string $game, ActionDispatcher $dispatcher): RedirectResponse
    {
        $model = $this->findGame($dispatcher, $game);

        $dispatcher->dispatch(SaveGame::class, $model->brand_id, GameInput::validateAndCreate($request->all()), $model);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Game saved.')]);

        return to_route('admin.game-ops.games.edit', $model->getKey());
    }

    public function retire(string $game, ActionDispatcher $dispatcher): RedirectResponse
    {
        $model = $this->findGame($dispatcher, $game);

        try {
            $dispatcher->dispatch(RetireGame::class, $model);
        } catch (ValidationException $exception) {
            // The page retires with a plain visit, not a form, so the refusal
            // (open match sessions, C1) is a toast.
            Inertia::flash('toast', ['type' => 'error', 'message' => (string) collect($exception->errors())->flatten()->first()]);

            return to_route('admin.game-ops.games.edit', $model->getKey());
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Game retired.')]);

        return to_route('admin.game-ops.games.edit', $model->getKey());
    }

    /**
     * Through the Query, over every brand this user may see: a game outside
     * the scope is a 404, a game of a visible brand with GameOps off is the
     * "module not enabled" page.
     */
    private function findGame(ActionDispatcher $dispatcher, string $game): Game
    {
        /** @var Game|null $model */
        $model = $dispatcher->query(GamesQuery::class, app(ConsoleScope::class)->brandIds())->find($game);

        abort_if($model === null, 404);

        $this->ensureOperatorOwns($model);

        return $model;
    }
}
