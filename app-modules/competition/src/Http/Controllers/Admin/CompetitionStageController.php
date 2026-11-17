<?php

declare(strict_types=1);

namespace Konventix\Competition\Http\Controllers\Admin;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Konventix\Competition\Actions\AddStage;
use Konventix\Competition\Actions\RemoveStage;
use Konventix\Competition\Actions\UpdateStage;
use Konventix\Competition\Data\StageData;
use Konventix\Competition\Http\Controllers\Admin\Concerns\AnswersTheDesk;
use Konventix\Competition\Http\Controllers\Admin\Concerns\ScopesToOperator;
use Konventix\Competition\Support\StageMapPoolWarning;
use Konventix\Platform\Authorization\ActionDispatcher;

/**
 * A competition's stages (board design §9.3): add one behind the last, change
 * a later one that has not started (#681), or remove an undrawn later one. The
 * rows through the view finders, the writes dispatched; `AddStage`,
 * `UpdateStage` and `RemoveStage` carry `manage-competitions`, like
 * the rest of the competition form (ADR-0015 step 4). Console copy is English.
 * A save whose best-of outgrows the discipline's map pool answers with a
 * warning, not an error (`StageMapPoolWarning`, #780).
 */
final class CompetitionStageController
{
    use AnswersTheDesk;
    use ScopesToOperator;

    public function store(Request $request, string $competition, ActionDispatcher $dispatcher): RedirectResponse
    {
        $model = $this->competitionRow($dispatcher, $competition);
        $data = StageData::validateAndCreate($request->all());

        $this->attempt(fn () => $dispatcher->dispatch(AddStage::class, $model, $data));

        return $this->done(__('Stage added.'), StageMapPoolWarning::forCompetition($model));
    }

    public function update(Request $request, string $stage, ActionDispatcher $dispatcher): RedirectResponse
    {
        $model = $this->stageRow($dispatcher, $stage);
        $data = StageData::validateAndCreate($request->all());

        $this->attempt(fn () => $dispatcher->dispatch(UpdateStage::class, $model, $data));

        return $this->done(__('Stage saved.'), StageMapPoolWarning::forStage($model));
    }

    public function destroy(string $stage, ActionDispatcher $dispatcher): RedirectResponse
    {
        $model = $this->stageRow($dispatcher, $stage);

        $this->attempt(fn () => $dispatcher->dispatch(RemoveStage::class, $model));

        return $this->done(__('Stage removed.'));
    }
}
