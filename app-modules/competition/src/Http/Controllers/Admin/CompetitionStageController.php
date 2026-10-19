<?php

declare(strict_types=1);

namespace Konventix\Competition\Http\Controllers\Admin;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Konventix\Competition\Actions\AddStage;
use Konventix\Competition\Actions\RemoveStage;
use Konventix\Competition\Data\StageData;
use Konventix\Competition\Http\Controllers\Admin\Concerns\AnswersTheDesk;
use Konventix\Competition\Http\Controllers\Admin\Concerns\ScopesToOperator;
use Konventix\Platform\Authorization\ActionDispatcher;

/**
 * A competition's stages (board design §9.3): add one behind the last, or
 * remove an undrawn later one. The rows through the view finders, the writes
 * dispatched; `AddStage` and `RemoveStage` carry `manage-competitions`, like
 * the rest of the competition form (ADR-0015 step 4). Console copy is English.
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

        return $this->done(__('Stage added.'));
    }

    public function destroy(string $stage, ActionDispatcher $dispatcher): RedirectResponse
    {
        $model = $this->stageRow($dispatcher, $stage);

        $this->attempt(fn () => $dispatcher->dispatch(RemoveStage::class, $model));

        return $this->done(__('Stage removed.'));
    }
}
