<?php

declare(strict_types=1);

namespace Konventix\Competition\Http\Controllers\Api;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Konventix\Competition\Actions\AddStage;
use Konventix\Competition\Actions\PairNextSwissRound;
use Konventix\Competition\Actions\RemoveStage;
use Konventix\Competition\Actions\UpdateStage;
use Konventix\Competition\Actions\UpdateStagePlan;
use Konventix\Competition\Data\CompetitionStagesApiData;
use Konventix\Competition\Data\StageApiData;
use Konventix\Competition\Data\StageData;
use Konventix\Competition\Data\StagePlanData;
use Konventix\Competition\Http\Controllers\Api\Concerns\ResolvesPlanningRows;
use Konventix\Competition\Models\Stage;
use Konventix\Competition\Models\StagePlan;
use Konventix\Competition\Queries\StagePlansQuery;
use Konventix\Competition\Queries\StagesAdminQuery;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Http\Api\Attributes\Endpoint;
use Konventix\Platform\Http\Api\Attributes\Returns;

/**
 * A competition's stages and their plans through the token API (#666): the
 * console's stage panel (`Admin\CompetitionStageController`) and the board's
 * Plan tab (`Admin\BoardPlanController`) over the same Actions. Adding and
 * removing a stage take `competition.manage-competitions`, the plan
 * `competition.manage-schedule`; the read takes `view-competitions` through
 * the console's stage finder.
 *
 * A later stage that has not started can be edited (`update`, #681/#687): the
 * first stage is the competition's own form, a stage that is drawn or holds a
 * match, a score, a standing or a call to play is final, and both answer 409.
 *
 * The read is here because the stage endpoints address a stage by id and the
 * competition's own read names only the first one. A stage never touches the
 * entrants. Only an undrawn last stage behind the first can be removed, so a
 * drawn bracket is never lost to a delete; a plan write moves times only
 * (the board's projection, and through it the end Agenda shows), never a
 * bracket, a match or an entrant.
 */
final class StageApiController
{
    use ResolvesPlanningRows;

    #[Endpoint(summary: 'List a competition\'s stages in play order, with their plans')]
    #[Returns(data: CompetitionStagesApiData::class)]
    public function index(Request $request, string $competition, ActionDispatcher $dispatcher): JsonResponse
    {
        $model = $this->competition($request, $dispatcher, $competition);

        $stages = $dispatcher->query(StagesAdminQuery::class, [$model->brand_id])
            ->where('competition_id', $model->getKey())
            ->orderBy('sequence')
            ->get();

        $plans = $dispatcher->query(StagePlansQuery::class, [$model->brand_id])->whereIn('stage_id', $stages->modelKeys())->get()->keyBy('stage_id');

        return response()->json(['data' => (new CompetitionStagesApiData(StageApiData::ofStages($stages, $plans)))->toArray()]);
    }

    #[Endpoint(summary: 'Add a stage behind the last one', errors: ['validation_failed', 'http_409'], request: StageData::class)]
    #[Returns(data: StageApiData::class, status: 201)]
    public function store(Request $request, string $competition, ActionDispatcher $dispatcher): JsonResponse
    {
        $model = $this->competition($request, $dispatcher, $competition);
        $data = StageData::validateAndCreate($request->all());

        /** @var Stage $stage */
        $stage = $this->refusing(fn () => $dispatcher->dispatch(AddStage::class, $model, $data));

        return response()->json(['data' => $this->row($dispatcher, $stage)->toArray()], 201);
    }

    #[Endpoint(summary: 'Replace a later stage that has not started: name, format, where its field comes from and its settings', errors: ['validation_failed', 'http_409'], request: StageData::class)]
    #[Returns(data: StageApiData::class)]
    public function update(Request $request, string $stage, ActionDispatcher $dispatcher): JsonResponse
    {
        $model = $this->stage($request, $dispatcher, $stage);
        $data = StageData::validateAndCreate($request->all());

        // The console's rules (#681), in the Action: the first stage belongs to the competition, a started one is final.
        $model = $this->refusing(fn () => $dispatcher->dispatch(UpdateStage::class, $model, $data));

        return response()->json(['data' => $this->row($dispatcher, $model)->toArray()]);
    }

    #[Endpoint(summary: 'Remove an undrawn last stage behind the first', errors: ['http_409'], noContent: true)]
    public function destroy(Request $request, string $stage, ActionDispatcher $dispatcher): Response
    {
        $model = $this->stage($request, $dispatcher, $stage);

        $this->refusing(fn () => $dispatcher->dispatch(RemoveStage::class, $model));

        return response()->noContent();
    }

    #[Endpoint(summary: 'Pair the next round of a Swiss stage from its standings; refused while the round is still being played, after the last round, and on any other format', errors: ['http_409'])]
    #[Returns(data: StageApiData::class)]
    public function pairNextRound(Request $request, string $stage, ActionDispatcher $dispatcher): JsonResponse
    {
        $model = $this->stage($request, $dispatcher, $stage);

        // The console's desk button (#792): the Action holds the rules, a refusal is a 409.
        $this->refusing(fn () => $dispatcher->dispatch(PairNextSwissRound::class, $model));

        return response()->json(['data' => $this->row($dispatcher, $model)->toArray()]);
    }

    #[Endpoint(summary: 'Replace a stage\'s plan; fields and round overrides not sent are cleared', errors: ['validation_failed', 'http_409'], request: StagePlanData::class)]
    #[Returns(data: StageApiData::class)]
    public function plan(Request $request, string $stage, ActionDispatcher $dispatcher): JsonResponse
    {
        $model = $this->stage($request, $dispatcher, $stage);
        $data = StagePlanData::validateAndCreate($request->all());

        $this->refusing(fn () => $dispatcher->dispatch(UpdateStagePlan::class, $model, $data));

        return response()->json(['data' => $this->row($dispatcher, $model)->toArray()]);
    }

    private function row(ActionDispatcher $dispatcher, Stage $stage): StageApiData
    {
        /** @var StagePlan|null $plan */
        $plan = $dispatcher->query(StagePlansQuery::class, [$stage->brand_id])->where('stage_id', $stage->getKey())->first();

        return StageApiData::ofStage($stage->refresh(), $plan);
    }
}
