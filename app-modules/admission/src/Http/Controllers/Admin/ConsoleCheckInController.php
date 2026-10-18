<?php

declare(strict_types=1);

namespace Konventix\Admission\Http\Controllers\Admin;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Konventix\Admission\Actions\CheckInFromConsole;
use Konventix\Admission\Data\ConsoleCheckInData;
use Konventix\Admission\Enums\CheckInRejectionReason;
use Konventix\Admission\Enums\CheckInResult;
use Konventix\Admission\Exceptions\ConsoleCheckInRefusedException;
use Konventix\Admission\Http\Controllers\Admin\Concerns\ResolvesConsoleRows;
use Konventix\Admission\Models\Admission;
use Konventix\Admission\Models\CheckIn;
use Konventix\Admission\Queries\AttendeeTicketQuery;
use Konventix\Admission\Support\LatestAcceptedCheckIn;
use Konventix\Admission\Support\OwedChecks;
use Konventix\Admission\Support\TicketReference;
use Konventix\Platform\Authorization\ActionDispatcher;

/**
 * Operator console: check a ticket in or out by hand (attendee-list design
 * §4.3, §5, D-ATT-03, D-ATT-04, #329). Route middleware already requires the
 * admin host, auth, `platform.access-admin` and the
 * `admission-console-check-in` rate limit; here the ticket is read through
 * `AttendeeTicketQuery` (403 without `check-in-attendees`, then 404 outside
 * the console scope), then the answers, then `CheckInFromConsole` is
 * dispatched (ADR-0015).
 *
 * It only translates. The check-in is decided by the core, never by the
 * dialog: a client that ignores a disabled button gets the same answer. A
 * refusal before any write (`ConsoleCheckInRefusedException`) and a
 * door-equivalent rejection (a rejected `CheckIn`) both come back as one
 * sentence under `check_in`, which the dialog shows — never a 500.
 *
 * The owed checks include the event-wide ones (`OwedChecks`).
 *
 * The event is the ticket's own, from the admission the route names, never
 * from input (carried ruling 1).
 */
final class ConsoleCheckInController
{
    use ResolvesConsoleRows;

    public function checkIn(Request $request, string $admission, ActionDispatcher $dispatcher): RedirectResponse
    {
        $model = $this->resolveAdmission($dispatcher, AttendeeTicketQuery::class, $admission);

        $data = ConsoleCheckInData::validateAndCreate($request->all());
        $data->ensureAnswersOwed(array_column(
            OwedChecks::for($model, LatestAcceptedCheckIn::dayFor($model->brand_id, $model->event_id, now())),
            'key',
        ));

        $this->record($request, $dispatcher, $model, 'in', $data->conditions);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Ticket :reference is checked in.', ['reference' => TicketReference::of($model->id)])]);

        return back();
    }

    public function checkOut(Request $request, string $admission, ActionDispatcher $dispatcher): RedirectResponse
    {
        $model = $this->resolveAdmission($dispatcher, AttendeeTicketQuery::class, $admission);

        $this->record($request, $dispatcher, $model, 'out', []);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Ticket :reference is checked out.', ['reference' => TicketReference::of($model->id)])]);

        return back();
    }

    /**
     * @param  list<array{key: string, outcome: string}>  $conditions
     *
     * @throws ValidationException
     */
    private function record(Request $request, ActionDispatcher $dispatcher, Admission $admission, string $direction, array $conditions): void
    {
        try {
            /** @var CheckIn $row */
            $row = $dispatcher->dispatch(
                CheckInFromConsole::class,
                $admission,
                $admission->event_id,
                (string) ($request->user() ?? abort(401))->getAuthIdentifier(),
                $direction,
                $conditions,
            );
        } catch (ConsoleCheckInRefusedException $refusal) {
            throw ValidationException::withMessages(['check_in' => $refusal->getMessage()]);
        }

        if ($row->result === CheckInResult::Rejected) {
            throw ValidationException::withMessages([
                'check_in' => CheckInRejectionReason::tryFrom((string) $row->reason_code)?->consoleSentence($direction)
                    ?? __('The check-in was refused.'),
            ]);
        }
    }
}
