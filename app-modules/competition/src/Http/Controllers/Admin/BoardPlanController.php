<?php

declare(strict_types=1);

namespace Konventix\Competition\Http\Controllers\Admin;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Konventix\Competition\Actions\UpdateStagePlan;
use Konventix\Competition\Data\StagePlanData;
use Konventix\Competition\Enums\Permission;
use Konventix\Competition\Exceptions\BoardWriteRefusedException;
use Konventix\Competition\Exceptions\CompetitionLifecycleException;
use Konventix\Competition\Http\Controllers\Admin\Concerns\AnswersTheDesk;
use Konventix\Competition\Http\Controllers\Admin\Concerns\ScopesToOperator;
use Konventix\Competition\Models\Stage;

/** The Plan tab's save and both drags on the board (board design §7.3, §7.4). `ManageSchedule`. */
final class BoardPlanController
{
    use AnswersTheDesk;
    use ScopesToOperator;

    public function update(Request $request, string $stage, UpdateStagePlan $update): RedirectResponse
    {
        Gate::authorize(Permission::ManageSchedule->value);

        /** @var Stage $model */
        $model = Stage::withoutBrandScope()->findOrFail($stage);
        $this->ensureOperatorOwns($model->brand_id);

        $data = StagePlanData::validateAndCreate($request->all());

        $this->attempt(function () use ($update, $model, $data): void {
            try {
                $update->handle($model, $data);
            } catch (CompetitionLifecycleException) {
                // The exception text names the competition by id, for the log;
                // the desk gets a catalog line instead (#375).
                throw BoardWriteRefusedException::planClosed();
            }
        });

        return $this->done(__('Plan saved.'));
    }
}
