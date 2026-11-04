<?php

declare(strict_types=1);

namespace Konventix\Admission\Http\Controllers\Admin;

use Inertia\Inertia;
use Inertia\Response;
use Konventix\Admission\Actions\IssueBadge;
use Konventix\Admission\Data\LabelStationOptionData;
use Konventix\Admission\Http\Controllers\Admin\Concerns\ResolvesConsoleRows;
use Konventix\Admission\Models\LabelStation;
use Konventix\Admission\Queries\AttendeeTicketQuery;
use Konventix\Admission\Queries\ReprintStationsQuery;
use Konventix\Admission\Support\BuildTicketDetail;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Operators\ConsoleSelectionClass;
use Konventix\Platform\Operators\SelectionClass;

/**
 * Operator console: one ticket (attendee-list design §4.4, D-ATT-05, #329)
 * — its reference, state, validity, holder and buyer, type, door checks,
 * full check-in history, the registration as Admission knows it, the badge
 * link and the same check-in / check-out actions as the list. The ticket is
 * read through `AttendeeTicketQuery` (403 without `check-in-attendees`, then
 * 404 outside the console scope); the badge link shows when `IssueBadge`
 * would be allowed for this very ticket (R3).
 */
#[ConsoleSelectionClass(SelectionClass::EventAddressed)]
final class TicketDetailController
{
    use ResolvesConsoleRows;

    public function show(string $admission, ActionDispatcher $dispatcher, BuildTicketDetail $detail): Response
    {
        $model = $this->resolveAdmission($dispatcher, AttendeeTicketQuery::class, $admission);

        $canPrint = $dispatcher->can(IssueBadge::class, $model);
        // The event's usable label stations for the reprint button (#655).
        $stations = $canPrint
            ? array_values($dispatcher->query(ReprintStationsQuery::class, $model)->orderBy('label')->orderBy('id')->get()
                ->map(fn (LabelStation $station): LabelStationOptionData => new LabelStationOptionData($station->id, $station->label))->all())
            : [];

        return Inertia::render('admin/tickets/Show', [
            'ticket' => $detail->build($model, now(), $canPrint, $stations),
        ]);
    }
}
