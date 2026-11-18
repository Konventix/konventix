<?php

declare(strict_types=1);

namespace Konventix\Staffing\Http\Controllers\Api;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Http\Api\Attributes\Endpoint;
use Konventix\Platform\Http\Api\Attributes\Returns;
use Konventix\Staffing\Actions\AddCrewMember;
use Konventix\Staffing\Actions\RemoveCrewFromTeam;
use Konventix\Staffing\Actions\RemoveCrewMember;
use Konventix\Staffing\Actions\SetCrewSeat;
use Konventix\Staffing\Actions\SetCrewTeamFunction;
use Konventix\Staffing\Data\CrewMatrixData;
use Konventix\Staffing\Data\CrewRowData;
use Konventix\Staffing\Exceptions\CrewTeamHeldByShifts;
use Konventix\Staffing\Exceptions\NotABrandMember;
use Konventix\Staffing\Exceptions\SeatCategoryGone;
use Konventix\Staffing\Exceptions\TeamGone;
use Konventix\Staffing\Http\Controllers\Api\Concerns\ResolvesEventRows;
use Konventix\Staffing\Http\Refusals;
use Konventix\Staffing\Models\CrewMember;
use Konventix\Staffing\Roster\CrewMatrixAssembler;
use Konventix\Staffing\Roster\EventRows;

/**
 * The crew list of an event through the token API (#661), the console's matrix
 * (`Admin\CrewController`) over the same Actions and finder Queries. Reading
 * takes `staffing.view-roster`, every write `staffing.manage-assignments`;
 * those are the Query's and the Action's own checks, so a controller here only
 * dispatches.
 *
 * What fires is what fires in the console and nothing more: adding a person
 * announces `CrewMemberAdded` (Admission issues the crew ticket for the whole
 * event), removing one `CrewMemberRemoved` (Admission revokes it); each write
 * leaves a `staffing.crew-*` audit entry naming the caller. No mail or notice
 * goes to the person (D-CRW-05). The read returns people, so it is a
 * personal-data read: a name and a handle, never an e-mail address.
 */
final class CrewApiController
{
    use ResolvesEventRows;

    #[Endpoint(summary: 'The crew list of an event as a matrix: its teams, and its people with the team they are in and what they do there')]
    #[Returns(data: CrewMatrixData::class)]
    public function index(Request $request, string $event, ActionDispatcher $dispatcher, CrewMatrixAssembler $assembler): JsonResponse
    {
        return response()->json(['data' => $assembler->matrix($this->summary($request, $dispatcher, $event))->toArray()]);
    }

    #[Endpoint(summary: 'Put a brand member on the crew list, with no team and no shift; they have entry to the whole event; adding twice changes nothing', errors: ['validation_failed'], requestShape: ['userId' => 'string'])]
    #[Returns(data: CrewRowData::class, status: 201)]
    public function store(Request $request, string $event, ActionDispatcher $dispatcher, CrewMatrixAssembler $assembler): JsonResponse
    {
        $summary = $this->summary($request, $dispatcher, $event);
        $userId = (string) $request->validate(['userId' => ['required', 'ulid']])['userId'];

        try {
            /** @var CrewMember $member */
            $member = $dispatcher->dispatch(AddCrewMember::class, $summary, $userId, $this->actorUserId());
        } catch (NotABrandMember $refusal) {
            throw Refusals::validation($refusal) ?? $refusal;
        }

        return response()->json(['data' => $assembler->row($summary, $member)->toArray()], 201);
    }

    #[Endpoint(summary: 'Take a person off the crew list; their crew ticket is revoked, also after a check-in, and the shifts they hold are released', noContent: true)]
    public function destroy(Request $request, string $event, string $member, ActionDispatcher $dispatcher): Response
    {
        $summary = $this->summary($request, $dispatcher, $event);

        $dispatcher->dispatch(RemoveCrewMember::class, (new EventRows($dispatcher))->crewMember($summary, $member), $this->actorUserId());

        return response()->noContent();
    }

    #[Endpoint(summary: 'Put a crew member in a team, or change what they do there: free text of at most 60 characters, empty for none', errors: ['validation_failed'], requestShape: ['function' => '?string'])]
    #[Returns(data: CrewRowData::class)]
    public function setFunction(Request $request, string $event, string $member, string $team, ActionDispatcher $dispatcher, CrewMatrixAssembler $assembler): JsonResponse
    {
        $summary = $this->summary($request, $dispatcher, $event);
        $rows = new EventRows($dispatcher);
        $model = $rows->crewMember($summary, $member);
        $teamModel = $rows->team($summary, $team);
        $validated = $request->validate(['function' => ['nullable', 'string', 'max:'.SetCrewTeamFunction::FUNCTION_MAX]]);

        try {
            $dispatcher->dispatch(SetCrewTeamFunction::class, $model, $teamModel, $validated['function'] ?? null, $this->actorUserId());
        } catch (TeamGone $refusal) {
            throw Refusals::validation($refusal) ?? $refusal;
        }

        return response()->json(['data' => $assembler->row($summary, $model)->toArray()]);
    }

    #[Endpoint(summary: 'Give a crew member a seat in a seating category of the event, change it, or take it back with null; they then pick their place in the seat picker; the same category twice changes nothing', errors: ['validation_failed'], requestShape: ['resourceTypeId' => '?string'])]
    #[Returns(data: CrewRowData::class)]
    public function setSeat(Request $request, string $event, string $member, ActionDispatcher $dispatcher, CrewMatrixAssembler $assembler): JsonResponse
    {
        $summary = $this->summary($request, $dispatcher, $event);
        $model = (new EventRows($dispatcher))->crewMember($summary, $member);
        $validated = $request->validate(['resourceTypeId' => ['nullable', 'ulid']]);

        try {
            $dispatcher->dispatch(SetCrewSeat::class, $model, $validated['resourceTypeId'] ?? null, $this->actorUserId());
        } catch (SeatCategoryGone $refusal) {
            throw Refusals::validation($refusal) ?? $refusal;
        }

        return response()->json(['data' => $assembler->row($summary, $model->refresh())->toArray()]);
    }

    #[Endpoint(summary: 'Take a crew member out of a team; they stay on the crew list and keep their ticket; refused while they hold a shift of that team', errors: ['validation_failed'])]
    #[Returns(data: CrewRowData::class)]
    public function clearTeam(Request $request, string $event, string $member, string $team, ActionDispatcher $dispatcher, CrewMatrixAssembler $assembler): JsonResponse
    {
        $summary = $this->summary($request, $dispatcher, $event);
        $rows = new EventRows($dispatcher);
        $model = $rows->crewMember($summary, $member);

        try {
            $dispatcher->dispatch(RemoveCrewFromTeam::class, $model, $rows->team($summary, $team), $this->actorUserId());
        } catch (CrewTeamHeldByShifts $refusal) {
            throw Refusals::validation($refusal) ?? $refusal;
        }

        return response()->json(['data' => $assembler->row($summary, $model)->toArray()]);
    }
}
