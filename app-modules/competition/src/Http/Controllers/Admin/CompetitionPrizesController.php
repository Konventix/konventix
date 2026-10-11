<?php

declare(strict_types=1);

namespace Konventix\Competition\Http\Controllers\Admin;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Konventix\Competition\Actions\SaveCompetitionPrizes;
use Konventix\Competition\Data\CompetitionPrizesInput;
use Konventix\Competition\Http\Controllers\Admin\Concerns\ScopesToOperator;
use Konventix\Competition\Models\Competition;
use Konventix\Competition\Queries\ConsoleCompetitionsQuery;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Operators\ConsoleScope;
use Konventix\Platform\Operators\ConsoleSelectionClass;
use Konventix\Platform\Operators\SelectionClass;

/**
 * Competition › Prizes (competition sponsors and prizes design §4): the
 * editor's Prizes section saves the whole ordered list here. Dispatcher-only
 * (ADR-0015): the competition comes from `ConsoleCompetitionsQuery` — the
 * capability first (403), then the console scope and the module gate (404) —
 * the body is validated next (422), and `SaveCompetitionPrizes` writes.
 */
#[ConsoleSelectionClass(SelectionClass::EventAddressed)]
final class CompetitionPrizesController
{
    use ScopesToOperator;

    public function update(Request $request, string $competition, ActionDispatcher $dispatcher): RedirectResponse
    {
        /** @var Competition|null $model */
        $model = $dispatcher->query(ConsoleCompetitionsQuery::class, app(ConsoleScope::class)->brandIds())->find($competition);

        abort_if($model === null, 404);

        $this->ensureOperatorOwns($model->brand_id);

        $dispatcher->dispatch(SaveCompetitionPrizes::class, $model, CompetitionPrizesInput::validateAndCreate($request->all()));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Prizes saved.')]);

        return to_route('admin.competitions.edit', $model->getKey());
    }
}
