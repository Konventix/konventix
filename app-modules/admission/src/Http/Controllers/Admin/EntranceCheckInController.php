<?php

declare(strict_types=1);

namespace Konventix\Admission\Http\Controllers\Admin;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;
use Konventix\Admission\Actions\ResolveScannedAdmission;
use Konventix\Admission\Data\EntranceTabsData;
use Konventix\Admission\Enums\CheckInRejectionReason;
use Konventix\Admission\Enums\Permission;
use Konventix\Admission\Http\Controllers\Admin\Concerns\ScopesToOperator;
use Konventix\Admission\Queries\AttendeeListQuery;
use Konventix\Admission\Support\BuildAttendeePage;
use Konventix\Admission\Support\LatestAcceptedCheckIn;
use Konventix\Admission\Support\TicketReference;
use Konventix\Platform\Operators\ConsoleSelectionClass;
use Konventix\Platform\Operators\SelectionClass;

/**
 * Operator console, "Einlass" → Check-in (#328, spec §4.1, D-ENT-08): the
 * fallback for a dead door device. A code from a USB scanner or the laptop
 * camera is verified for this event (`resolve`), and the page then finds the
 * ticket in the attendee list's own search and opens the ordinary check-in
 * dialog — the writes are `ConsoleCheckInController`'s, on the console
 * checkpoint, online only, exactly as from the attendee list.
 *
 * Capability first (403), then the operator scope (404). `show` lists nothing
 * until a search has two characters: this is a desk, not a second attendee
 * list.
 */
#[ConsoleSelectionClass(SelectionClass::EventAddressed)]
final class EntranceCheckInController
{
    use ScopesToOperator;

    private const int PER_PAGE = 10;

    private const int MIN_SEARCH = 2;

    public function show(Request $request, string $event, BuildAttendeePage $build): Response
    {
        Gate::authorize(Permission::CheckInAttendees->value);

        $summary = $this->findEventSummary($event);
        $search = trim($request->string('search')->toString());
        $open = $request->string('open')->toString();

        if (mb_strlen($search) >= self::MIN_SEARCH) {
            $page = $build->handle(
                $summary,
                $search,
                [],
                ['column' => AttendeeListQuery::SORT_NAME, 'direction' => 'asc'],
                self::PER_PAGE,
            );
            $attendees = $page['rows'];
            $outside = $page['outsideEveryDay'];
        } else {
            $attendees = new LengthAwarePaginator([], 0, self::PER_PAGE);
            $outside = LatestAcceptedCheckIn::day($summary->brand_id, $summary->event_id, now())->outsideEveryDay;
        }

        return Inertia::render('admin/entrance/CheckIn', [
            'tabs' => EntranceTabsData::ofEvent($summary, 'check-in'),
            'event' => ['id' => $summary->event_id, 'name' => $summary->name ?? $summary->event_id],
            'attendees' => $attendees,
            'filters' => ['search' => $search === '' ? null : $search, 'per_page' => self::PER_PAGE],
            'outsideEventDay' => $outside,
            'openAdmissionId' => str($open)->isUlid() ? $open : null,
        ]);
    }

    public function resolve(Request $request, string $event, ResolveScannedAdmission $resolve): JsonResponse
    {
        Gate::authorize(Permission::CheckInAttendees->value);

        $summary = $this->findEventSummary($event);
        $validated = $request->validate(['token' => ['required', 'string', 'max:2048']]);

        $result = $resolve->handle($validated['token'], $summary->brand_id, $summary->event_id);

        if ($result instanceof CheckInRejectionReason) {
            return response()->json(['reason' => $result->value, 'message' => $result->consoleSentence()], 422);
        }

        return response()->json(['admission_id' => $result->id, 'reference' => TicketReference::of($result->id)]);
    }
}
