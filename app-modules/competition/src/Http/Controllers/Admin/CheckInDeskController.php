<?php

declare(strict_types=1);

namespace Konventix\Competition\Http\Controllers\Admin;

use Illuminate\Http\RedirectResponse;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Konventix\Competition\Actions\CheckInEntrant;
use Konventix\Competition\Actions\UndoCheckIn;
use Konventix\Competition\Console\CheckInPageReader;
use Konventix\Competition\Exceptions\CompetitionEntryException;
use Konventix\Competition\Http\Controllers\Admin\Concerns\ScopesToOperator;
use Konventix\Competition\Queries\CheckInListQuery;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Operators\ConsoleScope;
use Konventix\Platform\Operators\ConsoleSelectionClass;
use Konventix\Platform\Operators\SelectionClass;

/**
 * The desk's check-in list (design §6, §9): who is here, and who may be let
 * in. The desk may check in or undo whatever the mode (§6), so the buttons
 * are not conditioned on `check_in_mode`; the mode is shown as context.
 *
 * ADR-0015 step 4 (R26, R27): the list is `CheckInListQuery`
 * (`check-in-entrants`, asked first, so a console account without the
 * capability reads 403 whatever it asks for); the competition and the
 * entrant are found through the view Queries; the page is
 * `CheckInPageReader`; both writes are dispatched. Console copy is English.
 */
#[ConsoleSelectionClass(SelectionClass::EventAddressed)]
class CheckInDeskController
{
    use ScopesToOperator;

    public function index(string $competition, ActionDispatcher $dispatcher, CheckInPageReader $reader): Response
    {
        $entrants = $dispatcher->query(CheckInListQuery::class, app(ConsoleScope::class)->brandIds());
        $model = $this->competitionRow($dispatcher, $competition);

        return Inertia::render('admin/competitions/desk/CheckIn', $reader->props(
            $model,
            $entrants->where('competition_id', $model->getKey())->orderBy('created_at')->get(),
        ));
    }

    public function checkIn(string $entrant, ActionDispatcher $dispatcher): RedirectResponse
    {
        $model = $this->entrantRow($dispatcher, $entrant);

        $this->run(fn () => $dispatcher->dispatch(CheckInEntrant::class, $model));

        return $this->done(__('Checked in.'));
    }

    public function undo(string $entrant, ActionDispatcher $dispatcher): RedirectResponse
    {
        $model = $this->entrantRow($dispatcher, $entrant);

        $this->run(fn () => $dispatcher->dispatch(UndoCheckIn::class, $model));

        return $this->done(__('Check-in undone.'));
    }

    /**
     * A refused check-in is a field error, not a 500: "two of them are still
     * outside" is the answer the desk needs, in the panel it is standing in.
     *
     * @param  callable(): mixed  $work
     */
    private function run(callable $work): void
    {
        try {
            $work();
        } catch (CompetitionEntryException $e) {
            throw ValidationException::withMessages(['entrant' => $e->getMessage()]);
        }
    }

    private function done(string $message): RedirectResponse
    {
        Inertia::flash('toast', ['type' => 'success', 'message' => $message]);

        return back();
    }
}
