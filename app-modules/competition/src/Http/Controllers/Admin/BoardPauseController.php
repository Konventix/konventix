<?php

declare(strict_types=1);

namespace Konventix\Competition\Http\Controllers\Admin;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Konventix\Competition\Actions\CreatePause;
use Konventix\Competition\Actions\DeletePause;
use Konventix\Competition\Actions\UpdatePause;
use Konventix\Competition\Data\PauseData;
use Konventix\Competition\Enums\Permission;
use Konventix\Competition\Http\Controllers\Admin\Concerns\AnswersTheDesk;
use Konventix\Competition\Http\Controllers\Admin\Concerns\ScopesToOperator;
use Konventix\Competition\Models\CompetitionPause;
use Konventix\Platform\Operators\ConsoleEventSources;

/**
 * The board's pause editor (board design §7.3): hand-entered pauses per
 * event. The event must be one of the console user's operator's, with
 * `competition` on (`ScopesToOperator`); an Agenda-sourced pause is refused
 * by the Action. `ManageSchedule`.
 */
final class BoardPauseController
{
    use AnswersTheDesk;
    use ScopesToOperator;

    public function store(Request $request, ConsoleEventSources $sources, CreatePause $create): RedirectResponse
    {
        Gate::authorize(Permission::ManageSchedule->value);

        $eventId = $request->string('event')->toString();
        $event = collect($this->operatorEvents($sources))->firstWhere('id', $eventId);

        abort_if($event === null, 404);

        $data = PauseData::validateAndCreate($request->except('event'));

        $this->attempt(fn () => $create->handle($event['brandId'], $eventId, $data));

        return $this->done(__('Pause saved.'));
    }

    public function update(Request $request, string $pause, UpdatePause $update): RedirectResponse
    {
        Gate::authorize(Permission::ManageSchedule->value);

        $model = $this->findPause($pause);
        $data = PauseData::validateAndCreate($request->all());

        $this->attempt(fn () => $update->handle($model, $data));

        return $this->done(__('Pause saved.'));
    }

    public function destroy(string $pause, DeletePause $delete): RedirectResponse
    {
        Gate::authorize(Permission::ManageSchedule->value);

        $model = $this->findPause($pause);

        $this->attempt(fn () => $delete->handle($model));

        return $this->done(__('Pause deleted.'));
    }

    private function findPause(string $pause): CompetitionPause
    {
        /** @var CompetitionPause $model */
        $model = CompetitionPause::withoutBrandScope()->findOrFail($pause);
        $this->ensureOperatorOwns($model->brand_id);

        return $model;
    }
}
