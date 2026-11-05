<?php

declare(strict_types=1);

namespace Konventix\Staffing\Http\Controllers\Api;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Http\Api\Attributes\Endpoint;
use Konventix\Platform\Http\Api\Attributes\Returns;
use Konventix\Platform\Http\Api\ListEnvelope;
use Konventix\Staffing\Data\AssignableMemberData;
use Konventix\Staffing\Data\StaffedShiftData;
use Konventix\Staffing\Http\Controllers\Api\Concerns\ResolvesEventRows;
use Konventix\Staffing\Models\Shift;
use Konventix\Staffing\Queries\AssignableMembersQuery;
use Konventix\Staffing\Queries\EventShiftsQuery;
use Konventix\Staffing\Roster\RosterAssembler;

/**
 * Who is on which shift, and who can be put there (#659): the console board's
 * people (`Admin\RosterController`) and its assign picker
 * (`Admin\AssignmentController::members`).
 *
 * Both answer people, so both are personal-data reads: a name and a handle
 * and the id to assign by, as the console shows them; never an e-mail address
 * (it is searched, not returned). The MCP tools for them are marked
 * `personalData`, so a call is recorded with the person and the client.
 */
final class RosterApiController
{
    use ResolvesEventRows;

    #[Endpoint(summary: 'List the shifts of an event with the people on each role, by start', query: ['team' => 'string', 'state' => 'string'])]
    #[Returns(list: true, data: StaffedShiftData::class)]
    public function index(Request $request, string $event, ActionDispatcher $dispatcher, RosterAssembler $assembler): JsonResponse
    {
        $summary = $this->summary($request, $dispatcher, $event);
        [$team, $state] = $this->shiftFilters($request);
        $page = $dispatcher->query(EventShiftsQuery::class, $summary, $team, $state)
            ->cursorPaginate(max(1, min((int) $request->query('limit', 50), 200)));
        $rows = $assembler->shiftRows($summary, collect($page->items()))->keyBy('id');

        return ListEnvelope::from($page, fn (Shift $shift): array => StaffedShiftData::fromRoster($rows[$shift->id])->toArray());
    }

    #[Endpoint(summary: 'Search the brand\'s members who can be put on a shift, by name, handle or e-mail (up to 20)', errors: ['validation_failed'], query: ['search' => 'string!'])]
    #[Returns(shape: [['userId' => 'string', 'displayName' => 'string', 'username' => '?string']])]
    public function members(Request $request, string $event, ActionDispatcher $dispatcher): JsonResponse
    {
        $summary = $this->summary($request, $dispatcher, $event);
        $term = trim((string) $request->validate(['search' => ['required', 'string', 'max:80']])['search']);

        $rows = $dispatcher->query(AssignableMembersQuery::class, $summary->brand_id, $term)
            ->get(['id', 'display_name', 'username']);

        return response()->json(['data' => $rows->map(static fn ($profile): array => AssignableMemberData::fromProfile($profile)->toArray())->values()->all()]);
    }
}
