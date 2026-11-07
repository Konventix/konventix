<?php

declare(strict_types=1);

namespace Konventix\Admission\Http\Controllers\Api;

use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Konventix\Admission\Data\AdmissionStatsData;
use Konventix\Admission\Data\AttendeeRowData;
use Konventix\Admission\Data\CheckInLogRowData;
use Konventix\Admission\Data\EventDoorCheckData;
use Konventix\Admission\Data\TicketDetailData;
use Konventix\Admission\Http\Controllers\Api\Concerns\ResolvesAdmissionRows;
use Konventix\Admission\Lookups\EntranceLookups;
use Konventix\Admission\Models\Admission;
use Konventix\Admission\Models\CheckIn;
use Konventix\Admission\Queries\AdmissionStatsEventQuery;
use Konventix\Admission\Queries\AttendeeEventQuery;
use Konventix\Admission\Queries\AttendeeListQuery;
use Konventix\Admission\Queries\AttendeeTicketQuery;
use Konventix\Admission\Queries\CheckInLogEventQuery;
use Konventix\Admission\Queries\CheckInLogQuery;
use Konventix\Admission\Support\BuildAdmissionStats;
use Konventix\Admission\Support\BuildAttendeePage;
use Konventix\Admission\Support\BuildTicketDetail;
use Konventix\Admission\Support\LatestAcceptedCheckIn;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Http\Api\Attributes\Endpoint;
use Konventix\Platform\Http\Api\Attributes\Returns;
use Konventix\Platform\Http\Api\ListEnvelope;

/**
 * The read side of an event's admission through the token API (#684): the
 * console's stats, attendee list, ticket page and check-in log over the same
 * finder Queries. Each is its Query's capability (`view-admissions`,
 * `check-in-attendees`, `view-check-in-log`); a controller here only
 * dispatches and shapes.
 *
 * The attendee list, a ticket and the log name people, so their routes are
 * personal-data reads and each successful call is audited. Nothing here
 * checks anybody in or out: the scan, the badge and the label jobs stay out
 * of the token API on purpose, so a ticket answers its state and history but
 * no badge link and no station.
 */
final class AttendanceApiController
{
    use ResolvesAdmissionRows;

    #[Endpoint(summary: 'Tickets per state and "checked in of issued" for an event, on the door\'s current day')]
    #[Returns(data: AdmissionStatsData::class)]
    public function stats(Request $request, string $event, ActionDispatcher $dispatcher, BuildAdmissionStats $stats): JsonResponse
    {
        $summary = $this->event($request, $dispatcher, AdmissionStatsEventQuery::class, $event);

        return response()->json(['data' => $stats->for($dispatcher, $summary)->toArray()]);
    }

    #[Endpoint(
        summary: 'List the tickets of an event with holder, buyer, seat and check-in state',
        errors: ['validation_failed'],
        query: ['search' => '?string', 'sort' => '?string', 'dir' => '?string', 'presence' => '?string', 'view' => '?string', 'ticket_type' => '?string', 'seat_type' => '?string', 'limit' => '?int', 'page' => '?int'],
    )]
    #[Returns(data: AttendeeRowData::class, list: true)]
    public function attendees(Request $request, string $event, ActionDispatcher $dispatcher, BuildAttendeePage $build): JsonResponse
    {
        $summary = $this->event($request, $dispatcher, AttendeeEventQuery::class, $event);

        $params = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'sort' => ['nullable', Rule::in(AttendeeListQuery::SORTS)],
            'dir' => ['nullable', Rule::in(['asc', 'desc'])],
            'presence' => ['nullable', Rule::in(AttendeeListQuery::FILTERS['presence'])],
            'view' => ['nullable', Rule::in(AttendeeListQuery::FILTERS['view'])],
            'ticket_type' => ['nullable', 'string', 'max:255'],
            'seat_type' => ['nullable', 'string', 'max:255'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:200'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);

        $column = $params['sort'] ?? AttendeeListQuery::SORT_NAME;
        // Newest activity first unless the reader chose a direction, as the console lists it.
        $direction = $params['dir'] ?? ($column === AttendeeListQuery::SORT_ACTIVITY ? 'desc' : 'asc');
        $filters = [
            'presence' => $params['presence'] ?? null,
            'view' => $params['view'] ?? null,
            'ticket_type' => $params['ticket_type'] ?? null,
            'seat_type' => $params['seat_type'] ?? null,
        ];
        $day = LatestAcceptedCheckIn::day($summary->brand_id, $summary->event_id, now());

        $page = $dispatcher
            ->query(AttendeeListQuery::class, $summary, $params['search'] ?? null, $filters, ['column' => $column, 'direction' => $direction], $day)
            ->simplePaginate((int) ($params['limit'] ?? 50));
        $rows = collect($build->rows(collect($page->items()), $day))->keyBy('admissionId');

        return ListEnvelope::fromPage($page, fn (Admission $admission): array => $rows->get($admission->id)->toArray());
    }

    #[Endpoint(summary: 'One ticket of an event: state, validity, holder and buyer, door checks, locks and its whole check-in history')]
    #[Returns(data: TicketDetailData::class)]
    public function ticket(Request $request, string $event, string $admission, ActionDispatcher $dispatcher, BuildTicketDetail $detail): JsonResponse
    {
        $summary = $this->event($request, $dispatcher, AttendeeEventQuery::class, $event);

        /** @var Admission $model */
        $model = $dispatcher->query(AttendeeTicketQuery::class, [$summary->brand_id])
            ->where('event_id', $summary->event_id)
            ->findOrFail($admission);

        return response()->json(['data' => $detail->build($model, now(), false)->toArray()]);
    }

    #[Endpoint(
        summary: 'The check-ins of an event, newest first: accepted, rejected and undone, with who took them',
        errors: ['validation_failed'],
        query: ['result' => '?string', 'checkpoint' => '?string', 'from' => '?string', 'to' => '?string', 'limit' => '?int', 'cursor' => '?string'],
    )]
    #[Returns(data: CheckInLogRowData::class, list: true)]
    public function log(Request $request, string $event, ActionDispatcher $dispatcher, EntranceLookups $lookups): JsonResponse
    {
        $summary = $this->event($request, $dispatcher, CheckInLogEventQuery::class, $event);

        $params = $request->validate([
            'result' => ['nullable', Rule::in(CheckInLogQuery::FILTERS['result'])],
            'checkpoint' => ['nullable', 'ulid'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:200'],
        ]);

        $checkpoint = $params['checkpoint'] ?? null;

        // A checkpoint of another event is no filter in the console; an API client gets told.
        if ($checkpoint !== null && ! $lookups->checkpoints($summary)->contains('id', $checkpoint)) {
            throw ValidationException::withMessages(['checkpoint' => __('Choose a checkpoint of this event.')]);
        }

        $labels = collect(EventDoorCheckData::ofProfile($lookups->profile($summary)))->pluck('label', 'key')->all();
        $from = isset($params['from']) ? CarbonImmutable::parse($params['from'])->utc() : null;
        $to = isset($params['to']) ? CarbonImmutable::parse($params['to'])->utc() : null;

        $page = $dispatcher
            ->query(CheckInLogQuery::class, $summary, ['result' => $params['result'] ?? null, 'checkpoint' => $checkpoint], $from, $to)
            ->cursorPaginate((int) ($params['limit'] ?? 50));

        return ListEnvelope::from($page, fn (CheckIn $row): array => CheckInLogRowData::ofCheckIn($row, $labels)->toArray());
    }
}
