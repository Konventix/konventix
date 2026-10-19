<?php

declare(strict_types=1);

namespace Konventix\Competition\Http\Controllers\Admin;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Konventix\Competition\Actions\UpdateStagePlan;
use Konventix\Competition\Data\StagePlanData;
use Konventix\Competition\Exceptions\BoardWriteRefusedException;
use Konventix\Competition\Exceptions\CompetitionLifecycleException;
use Konventix\Competition\Http\Controllers\Admin\Concerns\AnswersTheDesk;
use Konventix\Competition\Http\Controllers\Admin\Concerns\ScopesToOperator;
use Konventix\Platform\Authorization\ActionDispatcher;

/** The Plan tab's save and both drags on the board (board design §7.3, §7.4). `UpdateStagePlan` carries `ManageSchedule` (ADR-0015 step 4). */
final class BoardPlanController
{
    use AnswersTheDesk;
    use ScopesToOperator;

    public function update(Request $request, string $stage, ActionDispatcher $dispatcher): RedirectResponse
    {
        $model = $this->stageRow($dispatcher, $stage);
        $data = StagePlanData::validateAndCreate($request->all());

        $this->attempt(function () use ($dispatcher, $model, $data): void {
            try {
                $dispatcher->dispatch(UpdateStagePlan::class, $model, $data);
            } catch (CompetitionLifecycleException) {
                // The exception text names the competition by id, for the log;
                // the desk gets a catalog line instead (#375).
                throw BoardWriteRefusedException::planClosed();
            }
        });

        return $this->done(__('Plan saved.'));
    }
}
