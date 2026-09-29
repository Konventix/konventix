<?php

declare(strict_types=1);

namespace Konventix\Competition\Http\Controllers\Admin;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Konventix\Competition\Actions\AddStage;
use Konventix\Competition\Actions\RemoveStage;
use Konventix\Competition\Data\StageData;
use Konventix\Competition\Enums\Permission;
use Konventix\Competition\Http\Controllers\Admin\Concerns\AnswersTheDesk;
use Konventix\Competition\Http\Controllers\Admin\Concerns\ScopesToOperator;
use Konventix\Competition\Models\Competition;
use Konventix\Competition\Models\Stage;

/**
 * A competition's stages (board design §9.3): add one behind the last, or
 * remove an undrawn later one. `ManageCompetitions`, like the rest of the
 * competition form. Console copy is English.
 */
final class CompetitionStageController
{
    use AnswersTheDesk;
    use ScopesToOperator;

    public function store(Request $request, string $competition, AddStage $add): RedirectResponse
    {
        Gate::authorize(Permission::ManageCompetitions->value);

        /** @var Competition $model */
        $model = Competition::withoutBrandScope()->findOrFail($competition);
        $this->ensureOperatorOwns($model->brand_id);

        $data = StageData::validateAndCreate($request->all());

        $this->attempt(fn () => $add->handle($model, $data));

        return $this->done(__('Stage added.'));
    }

    public function destroy(string $stage, RemoveStage $remove): RedirectResponse
    {
        Gate::authorize(Permission::ManageCompetitions->value);

        /** @var Stage $model */
        $model = Stage::withoutBrandScope()->findOrFail($stage);
        $this->ensureOperatorOwns($model->brand_id);

        $this->attempt(fn () => $remove->handle($model));

        return $this->done(__('Stage removed.'));
    }
}
