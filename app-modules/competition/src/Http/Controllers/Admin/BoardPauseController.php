<?php

declare(strict_types=1);

namespace Konventix\Competition\Http\Controllers\Admin;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Konventix\Competition\Actions\CreatePause;
use Konventix\Competition\Actions\DeletePause;
use Konventix\Competition\Actions\UpdatePause;
use Konventix\Competition\Data\PauseData;
use Konventix\Competition\Http\Controllers\Admin\Concerns\AnswersTheDesk;
use Konventix\Competition\Http\Controllers\Admin\Concerns\ScopesToOperator;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Operators\ConsoleEventSources;

/**
 * The board's pause editor (board design §7.3): hand-entered pauses per
 * event. A new pause's event must be one of the console's
 * (`operatorEvents()`, 404 otherwise); an existing pause is read through
 * `PausesAdminQuery`. The Actions carry `ManageSchedule` and refuse an
 * Agenda-sourced pause (ADR-0015 step 4).
 */
final class BoardPauseController
{
    use AnswersTheDesk;
    use ScopesToOperator;

    public function store(Request $request, ConsoleEventSources $sources, ActionDispatcher $dispatcher): RedirectResponse
    {
        $eventId = $request->string('event')->toString();
        $event = collect($this->operatorEvents($sources))->firstWhere('id', $eventId);

        abort_if($event === null, 404);

        $data = PauseData::validateAndCreate($request->except('event'));

        $this->attempt(fn () => $dispatcher->dispatch(CreatePause::class, $event['brandId'], $eventId, $data));

        return $this->done(__('Pause saved.'));
    }

    public function update(Request $request, string $pause, ActionDispatcher $dispatcher): RedirectResponse
    {
        $model = $this->pauseRow($dispatcher, $pause);
        $data = PauseData::validateAndCreate($request->all());

        $this->attempt(fn () => $dispatcher->dispatch(UpdatePause::class, $model, $data));

        return $this->done(__('Pause saved.'));
    }

    public function destroy(string $pause, ActionDispatcher $dispatcher): RedirectResponse
    {
        $model = $this->pauseRow($dispatcher, $pause);

        $this->attempt(fn () => $dispatcher->dispatch(DeletePause::class, $model));

        return $this->done(__('Pause deleted.'));
    }
}
