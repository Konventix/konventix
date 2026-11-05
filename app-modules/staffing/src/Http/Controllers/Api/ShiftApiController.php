<?php

declare(strict_types=1);

namespace Konventix\Staffing\Http\Controllers\Api;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Http\Api\Attributes\Endpoint;
use Konventix\Platform\Http\Api\Attributes\Returns;
use Konventix\Platform\Http\Api\ListEnvelope;
use Konventix\Staffing\Actions\CancelShift;
use Konventix\Staffing\Actions\CreateShift;
use Konventix\Staffing\Actions\PublishShift;
use Konventix\Staffing\Actions\UpdateShift;
use Konventix\Staffing\Data\ShiftData;
use Konventix\Staffing\Data\ShiftInput;
use Konventix\Staffing\Data\ShiftUpdateInput;
use Konventix\Staffing\Exceptions\RoleHasAssignments;
use Konventix\Staffing\Exceptions\RoleNameTaken;
use Konventix\Staffing\Exceptions\ShiftOutsideEventSpan;
use Konventix\Staffing\Exceptions\ShiftRoleGone;
use Konventix\Staffing\Exceptions\ShiftVersionConflict;
use Konventix\Staffing\Exceptions\StaffingRefused;
use Konventix\Staffing\Exceptions\TeamGone;
use Konventix\Staffing\Http\Controllers\Api\Concerns\ResolvesEventRows;
use Konventix\Staffing\Http\Refusals;
use Konventix\Staffing\Models\EventSummary;
use Konventix\Staffing\Models\Shift;
use Konventix\Staffing\Queries\EventShiftsQuery;
use Konventix\Staffing\Roster\EventRows;
use Konventix\Staffing\Roster\RosterAssembler;

/**
 * The shifts of one event through the token API (#659): the console's shift
 * writes (`Admin\ShiftController`) over the same Actions, which carry
 * `staffing.manage-shifts` and, for roles given or changed,
 * `staffing.manage-shift-roles`. A refusal is the console's sentence as a 422;
 * a stale edit is a 409, since "reloaded" means nothing to a script.
 *
 * Publishing and cancelling announce what the console's do: the audit entry,
 * the public crew section's cache, and Admission's crew badges (cancelling
 * releases every person on the shift). No mail goes out. A dry run discards
 * all of it with its transaction.
 */
final class ShiftApiController
{
    use ResolvesEventRows;

    #[Endpoint(summary: 'List the shifts of an event with their roles and headcounts, by start', query: ['team' => 'string', 'state' => 'string'])]
    #[Returns(list: true, data: ShiftData::class)]
    public function index(Request $request, string $event, ActionDispatcher $dispatcher, RosterAssembler $assembler): JsonResponse
    {
        $summary = $this->summary($request, $dispatcher, $event);
        [$team, $state] = $this->shiftFilters($request);
        $page = $dispatcher->query(EventShiftsQuery::class, $summary, $team, $state)
            ->cursorPaginate(max(1, min((int) $request->query('limit', 50), 200)));
        $rows = $assembler->shiftRows($summary, collect($page->items()))->keyBy('id');

        return ListEnvelope::from($page, fn (Shift $shift): array => ShiftData::fromRoster($rows[$shift->id])->toArray());
    }

    #[Endpoint(summary: 'Create a draft shift with its roles', errors: ['validation_failed'], request: ShiftInput::class)]
    #[Returns(data: ShiftData::class, status: 201)]
    public function store(Request $request, string $event, ActionDispatcher $dispatcher, RosterAssembler $assembler): JsonResponse
    {
        $summary = $this->summary($request, $dispatcher, $event);
        $input = ShiftInput::from($request->validate(ShiftInput::requestRules()));
        $team = (new EventRows($dispatcher))->team($summary, $input->teamId);

        try {
            /** @var Shift $shift */
            $shift = $dispatcher->dispatch(CreateShift::class, $summary, $team, $input);
        } catch (ShiftOutsideEventSpan $refusal) {
            throw Refusals::validation($refusal) ?? $refusal;
        }

        return response()->json(['data' => $this->data($assembler, $summary, $shift)->toArray()], 201);
    }

    #[Endpoint(summary: 'Change a shift, its roles included, at the version it was read at', errors: ['validation_failed', 'http_409'], request: ShiftUpdateInput::class)]
    #[Returns(data: ShiftData::class)]
    public function update(Request $request, string $event, string $shift, ActionDispatcher $dispatcher, RosterAssembler $assembler): JsonResponse
    {
        $summary = $this->summary($request, $dispatcher, $event);
        $model = (new EventRows($dispatcher))->shift($summary, $shift);
        $validated = $request->validate(ShiftUpdateInput::requestRules());

        try {
            $model = $dispatcher->dispatch(UpdateShift::class, $model, ShiftInput::from($validated), (int) $validated['version']);
        } catch (ShiftVersionConflict|ShiftRoleGone) {
            abort(409, 'The shift changed since you read it. Read it again and send the change with its current version.');
        } catch (StaffingRefused|RoleHasAssignments|ShiftOutsideEventSpan|TeamGone|RoleNameTaken $refusal) {
            throw Refusals::validation($refusal) ?? $refusal;
        }

        return response()->json(['data' => $this->data($assembler, $summary, $model)->toArray()]);
    }

    #[Endpoint(summary: 'Publish a draft shift so helpers can sign up', errors: ['validation_failed'])]
    #[Returns(data: ShiftData::class)]
    public function publish(Request $request, string $event, string $shift, ActionDispatcher $dispatcher, RosterAssembler $assembler): JsonResponse
    {
        $summary = $this->summary($request, $dispatcher, $event);
        $model = (new EventRows($dispatcher))->shift($summary, $shift);

        try {
            $model = $dispatcher->dispatch(PublishShift::class, $model, $this->actorUserId());
        } catch (StaffingRefused $refusal) {
            throw Refusals::validation($refusal) ?? $refusal;
        }

        return response()->json(['data' => $this->data($assembler, $summary, $model)->toArray()]);
    }

    #[Endpoint(summary: 'Cancel a shift and release everyone on it')]
    #[Returns(data: ShiftData::class)]
    public function cancel(Request $request, string $event, string $shift, ActionDispatcher $dispatcher, RosterAssembler $assembler): JsonResponse
    {
        $summary = $this->summary($request, $dispatcher, $event);
        $model = $dispatcher->dispatch(CancelShift::class, (new EventRows($dispatcher))->shift($summary, $shift), $this->actorUserId());

        return response()->json(['data' => $this->data($assembler, $summary, $model)->toArray()]);
    }

    private function data(RosterAssembler $assembler, EventSummary $summary, Shift $shift): ShiftData
    {
        return ShiftData::fromRoster($assembler->shiftRows($summary, collect([$shift]))->firstOrFail());
    }
}
