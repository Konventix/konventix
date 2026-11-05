<?php

declare(strict_types=1);

namespace Konventix\Staffing\Http\Controllers\Api;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Http\Api\Attributes\Endpoint;
use Konventix\Platform\Http\Api\Attributes\Returns;
use Konventix\Staffing\Actions\AssignShiftRole;
use Konventix\Staffing\Actions\ConfirmAssignment;
use Konventix\Staffing\Actions\DeclineAssignment;
use Konventix\Staffing\Actions\ReleaseAssignment;
use Konventix\Staffing\Data\AssignmentData;
use Konventix\Staffing\Exceptions\NotABrandMember;
use Konventix\Staffing\Exceptions\ShiftRoleUnavailableException;
use Konventix\Staffing\Exceptions\StaffingRefused;
use Konventix\Staffing\Http\Controllers\Api\Concerns\ResolvesEventRows;
use Konventix\Staffing\Http\Refusals;
use Konventix\Staffing\Models\Assignment;
use Konventix\Staffing\Roster\EventRows;

/**
 * A lead's half of who is on which shift through the token API (#659):
 * assign, confirm, decline and release, over the Actions of the console's
 * `Admin\AssignmentController`, all `staffing.manage-assignments`. Taking a
 * shift and giving it back are a helper's own acts and have no endpoint.
 *
 * What fires is what fires in the console and nothing more: a placement or a
 * confirmation announces `AssignmentAccepted` (Admission issues the crew
 * badge), a release `AssignmentReleased` (Admission revokes it) and, when it
 * opens a gap, `ShiftUnderstaffed`; each leaves a `staffing.*` audit entry
 * naming the caller. No mail or notice goes to the person.
 */
final class AssignmentApiController
{
    use ResolvesEventRows;

    #[Endpoint(summary: 'Put a member on a role of a published shift; accepted outright, even on an approval team', errors: ['validation_failed'], requestShape: ['userId' => 'string'])]
    #[Returns(data: AssignmentData::class, status: 201)]
    public function assign(Request $request, string $event, string $role, ActionDispatcher $dispatcher): JsonResponse
    {
        $summary = $this->summary($request, $dispatcher, $event);
        $model = (new EventRows($dispatcher))->shiftRole($summary, $role);
        $userId = (string) $request->validate(['userId' => ['required', 'ulid']])['userId'];

        try {
            /** @var Assignment $assignment */
            $assignment = $dispatcher->dispatch(AssignShiftRole::class, $model, $userId, $this->actorUserId());
        } catch (NotABrandMember|ShiftRoleUnavailableException $refusal) {
            throw Refusals::validation($refusal, 'userId', onBehalf: true) ?? $refusal;
        }

        return response()->json(['data' => AssignmentData::fromModel($assignment)->toArray()], 201);
    }

    #[Endpoint(summary: 'Confirm an offered assignment on an approval team', errors: ['validation_failed'])]
    #[Returns(data: AssignmentData::class)]
    public function confirm(Request $request, string $event, string $assignment, ActionDispatcher $dispatcher): JsonResponse
    {
        $model = $this->assignment($request, $dispatcher, $event, $assignment);

        try {
            $model = $dispatcher->dispatch(ConfirmAssignment::class, $model, $this->actorUserId());
        } catch (ShiftRoleUnavailableException|StaffingRefused $refusal) {
            throw Refusals::validation($refusal) ?? $refusal;
        }

        return response()->json(['data' => AssignmentData::fromModel($model)->toArray()]);
    }

    #[Endpoint(summary: 'Turn down an offered assignment on an approval team', errors: ['validation_failed'])]
    #[Returns(data: AssignmentData::class)]
    public function decline(Request $request, string $event, string $assignment, ActionDispatcher $dispatcher): JsonResponse
    {
        $model = $this->assignment($request, $dispatcher, $event, $assignment);

        try {
            $model = $dispatcher->dispatch(DeclineAssignment::class, $model, $this->actorUserId());
        } catch (StaffingRefused $refusal) {
            throw Refusals::validation($refusal) ?? $refusal;
        }

        return response()->json(['data' => AssignmentData::fromModel($model)->toArray()]);
    }

    #[Endpoint(summary: 'Take a person off a role; releasing a released slot changes nothing')]
    #[Returns(data: AssignmentData::class)]
    public function release(Request $request, string $event, string $assignment, ActionDispatcher $dispatcher): JsonResponse
    {
        $model = $dispatcher->dispatch(ReleaseAssignment::class, $this->assignment($request, $dispatcher, $event, $assignment), 'released', $this->actorUserId());

        return response()->json(['data' => AssignmentData::fromModel($model)->toArray()]);
    }

    private function assignment(Request $request, ActionDispatcher $dispatcher, string $event, string $assignment): Assignment
    {
        return (new EventRows($dispatcher))->assignment($this->summary($request, $dispatcher, $event), $assignment);
    }
}
