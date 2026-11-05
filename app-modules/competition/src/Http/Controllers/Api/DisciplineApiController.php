<?php

declare(strict_types=1);

namespace Konventix\Competition\Http\Controllers\Api;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Konventix\Competition\Actions\CreateDiscipline;
use Konventix\Competition\Actions\UpdateDiscipline;
use Konventix\Competition\Data\DisciplineApiData;
use Konventix\Competition\Data\DisciplineData;
use Konventix\Competition\Enums\Permission;
use Konventix\Competition\Http\Controllers\Api\Concerns\ResolvesPlanningRows;
use Konventix\Competition\Models\Discipline;
use Konventix\Competition\Queries\DisciplineLookupQuery;
use Konventix\Competition\Queries\DisciplinesAdminQuery;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Http\Api\Attributes\Endpoint;
use Konventix\Platform\Http\Api\Attributes\Returns;
use Konventix\Platform\Http\Api\ListEnvelope;

/**
 * A brand's disciplines through the token API (#666): the console's discipline
 * pages (`Admin\DisciplineAdminController`) over the same finder Query and
 * Actions, writes behind `competition.manage-disciplines`, the list also readable with
 * `competition.manage-competitions` (`DisciplineLookupQuery`). No delete: the console
 * has none either.
 */
final class DisciplineApiController
{
    use ResolvesPlanningRows;

    #[Endpoint(summary: 'List the brand\'s disciplines, by creation', query: ['search' => 'string'])]
    #[Returns(list: true, data: DisciplineApiData::class)]
    public function index(Request $request, ActionDispatcher $dispatcher): JsonResponse
    {
        $brandId = (string) $this->brand($request)->getKey();
        $search = $request->validate(['search' => ['nullable', 'string', 'max:255']])['search'] ?? null;

        // `manage-competitions` may read the list too (#666): whoever manages
        // disciplines gets the admin finder, everyone else the lookup, which
        // the dispatcher refuses without `manage-competitions`.
        $query = Actor::fromPrincipal($request->user())->can(Permission::ManageDisciplines) ? DisciplinesAdminQuery::class : DisciplineLookupQuery::class;

        $page = $dispatcher->query($query, [$brandId], $search)
            ->orderBy('id')
            ->cursorPaginate(max(1, min((int) $request->query('limit', 50), 200)));

        return ListEnvelope::from($page, fn (Discipline $discipline): array => DisciplineApiData::ofDiscipline($discipline)->toArray());
    }

    #[Endpoint(summary: 'Create a discipline', errors: ['validation_failed'], request: DisciplineData::class)]
    #[Returns(data: DisciplineApiData::class, status: 201)]
    public function store(Request $request, ActionDispatcher $dispatcher): JsonResponse
    {
        $brandId = (string) $this->brand($request)->getKey();
        $data = DisciplineData::validateAndCreate($request->all());

        /** @var Discipline $discipline */
        $discipline = $dispatcher->dispatch(CreateDiscipline::class, $brandId, $data);

        return response()->json(['data' => DisciplineApiData::ofDiscipline($discipline)->toArray()], 201);
    }

    #[Endpoint(summary: 'Replace a discipline\'s settings', errors: ['validation_failed'], request: DisciplineData::class)]
    #[Returns(data: DisciplineApiData::class)]
    public function update(Request $request, string $discipline, ActionDispatcher $dispatcher): JsonResponse
    {
        $model = $this->discipline($request, $dispatcher, $discipline);
        $data = DisciplineData::validateAndCreate($request->all());

        /** @var Discipline $model */
        $model = $dispatcher->dispatch(UpdateDiscipline::class, $model, $data);

        return response()->json(['data' => DisciplineApiData::ofDiscipline($model)->toArray()]);
    }
}
