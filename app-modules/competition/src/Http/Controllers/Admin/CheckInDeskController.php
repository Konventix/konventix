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
use Konventix\Platform\Slots\ConsoleSlots;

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
 *
 * The page carries the `competition.desk.check-in` UI slot (ADR-0003),
 * resolved with the competition's brand in context (`ConsoleSlots`): other
 * modules show their panel next to the team the desk has selected —
 * Resources marks the roster's seats on the plan (D-RES-04). The context is
 * `eventId`, `brandId` and `competitionId`.
 */
#[ConsoleSelectionClass(SelectionClass::EventAddressed)]
class CheckInDeskController
{
    use ScopesToOperator;

    public function index(string $competition, ActionDispatcher $dispatcher, CheckInPageReader $reader, ConsoleSlots $slots): Response
    {
        $list = $dispatcher->query(CheckInListQuery::class, app(ConsoleScope::class)->brandIds());
        $model = $this->competitionRow($dispatcher, $competition);

        return Inertia::render('admin/competitions/desk/CheckIn', [
            ...$reader->props(
                $model,
                $list->where('competition_id', $model->getKey())->orderBy('created_at')->get(),
            ),
            // Other modules' panels on the desk (F3c, D-RES-04: Resources'
            // seat locator). The page binds the team it has selected to
            // them; it knows nothing of what they show.
            'slots' => $slots->for('competition.desk.check-in', $model->brand_id, [
                'eventId' => $model->event_id,
                'brandId' => $model->brand_id,
                'competitionId' => (string) $model->getKey(),
            ]),
        ]);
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
