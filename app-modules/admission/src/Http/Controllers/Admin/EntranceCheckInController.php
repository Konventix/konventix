<?php

declare(strict_types=1);

namespace Konventix\Admission\Http\Controllers\Admin;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Inertia\Inertia;
use Inertia\Response;
use Konventix\Admission\Data\EntranceTabsData;
use Konventix\Admission\Doors\ResolveScannedAdmission;
use Konventix\Admission\Enums\CheckInRejectionReason;
use Konventix\Admission\Http\Controllers\Admin\Concerns\ResolvesConsoleRows;
use Konventix\Admission\Queries\AttendeeEventQuery;
use Konventix\Admission\Queries\AttendeeListQuery;
use Konventix\Admission\Support\BuildAttendeePage;
use Konventix\Admission\Support\LatestAcceptedCheckIn;
use Konventix\Admission\Support\TicketReference;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Operators\ConsoleSelectionClass;
use Konventix\Platform\Operators\SelectionClass;
use Konventix\Platform\Slots\ConsoleSlots;

/**
 * Operator console, "Einlass" → Check-in (#328, spec §4.1, D-ENT-08): the
 * fallback for a dead door device. A code from a USB scanner or the laptop
 * camera is verified for this event (`resolve`), and the page then finds the
 * ticket in the attendee list's own search and opens the ordinary check-in
 * dialog — the writes are `ConsoleCheckInController`'s, on the console
 * checkpoint, online only, exactly as from the attendee list.
 *
 * The event is read through `AttendeeEventQuery` (403 without
 * `check-in-attendees`, then 404 outside the console scope); the scanned code
 * is then resolved by `Doors\ResolveScannedAdmission`, which verifies the
 * proof (addendum R12). `show` lists nothing until a search has two
 * characters: this is a desk, not a second attendee list.
 *
 * The page carries the `admission.entrance.check-in` UI slot (ADR-0003),
 * resolved with the event's brand in context (`ConsoleSlots`): other modules
 * show their panel next to the guest the desk has selected — Resources draws
 * the guest's seat on the plan (D-RES-04). The context is `eventId` and
 * `brandId`; Admission reads nothing from the contributions.
 */
#[ConsoleSelectionClass(SelectionClass::EventAddressed)]
final class EntranceCheckInController
{
    use ResolvesConsoleRows;

    private const int PER_PAGE = 10;

    private const int MIN_SEARCH = 2;

    public function show(Request $request, string $event, ActionDispatcher $dispatcher, BuildAttendeePage $build, ConsoleSlots $slots): Response
    {
        $summary = $this->resolveEvent($dispatcher, AttendeeEventQuery::class, $event);
        $search = trim($request->string('search')->toString());
        $open = $request->string('open')->toString();
        $day = LatestAcceptedCheckIn::day($summary->brand_id, $summary->event_id, now());

        if (mb_strlen($search) >= self::MIN_SEARCH) {
            $attendees = $build->page(
                $dispatcher->query(
                    AttendeeListQuery::class,
                    $summary,
                    $search,
                    [],
                    ['column' => AttendeeListQuery::SORT_NAME, 'direction' => 'asc'],
                    $day,
                ),
                $day,
                self::PER_PAGE,
            )['rows'];
        } else {
            $attendees = new LengthAwarePaginator([], 0, self::PER_PAGE);
        }

        return Inertia::render('admin/entrance/CheckIn', [
            'tabs' => EntranceTabsData::ofEvent($summary, 'check-in'),
            'event' => ['id' => $summary->event_id, 'name' => $summary->name ?? $summary->event_id],
            'attendees' => $attendees,
            'filters' => ['search' => $search === '' ? null : $search, 'per_page' => self::PER_PAGE],
            'outsideEventDay' => $day->outsideEveryDay,
            'openAdmissionId' => str($open)->isUlid() ? $open : null,
            // Other modules' panels on the desk (F3c, D-RES-04: Resources'
            // seat locator). The page binds the ticket it has selected to
            // them; it knows nothing of what they show.
            'slots' => $slots->for('admission.entrance.check-in', $summary->brand_id, [
                'eventId' => $summary->event_id,
                'brandId' => $summary->brand_id,
            ]),
        ]);
    }

    public function resolve(Request $request, string $event, ActionDispatcher $dispatcher, ResolveScannedAdmission $resolver): JsonResponse
    {
        $summary = $this->resolveEvent($dispatcher, AttendeeEventQuery::class, $event);
        $validated = $request->validate(['token' => ['required', 'string', 'max:2048']]);

        $result = $resolver->resolve($validated['token'], $summary->brand_id, $summary->event_id);

        if ($result instanceof CheckInRejectionReason) {
            return response()->json(['reason' => $result->value, 'message' => $result->consoleSentence()], 422);
        }

        return response()->json(['admission_id' => $result->id, 'reference' => TicketReference::of($result->id)]);
    }
}
