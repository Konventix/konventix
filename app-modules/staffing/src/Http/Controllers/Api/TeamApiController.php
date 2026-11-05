<?php

declare(strict_types=1);

namespace Konventix\Staffing\Http\Controllers\Api;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Http\Api\Attributes\Endpoint;
use Konventix\Platform\Http\Api\Attributes\Returns;
use Konventix\Platform\Http\Api\ListEnvelope;
use Konventix\Staffing\Actions\CreateTeam;
use Konventix\Staffing\Actions\DeleteTeam;
use Konventix\Staffing\Actions\UpdateTeam;
use Konventix\Staffing\Data\RosterTeamData;
use Konventix\Staffing\Data\TeamInput;
use Konventix\Staffing\Exceptions\TeamHasShifts;
use Konventix\Staffing\Exceptions\TeamNameTaken;
use Konventix\Staffing\Http\Controllers\Api\Concerns\ResolvesEventRows;
use Konventix\Staffing\Http\Refusals;
use Konventix\Staffing\Models\EventSummary;
use Konventix\Staffing\Models\Team;
use Konventix\Staffing\Queries\RosterQuery;
use Konventix\Staffing\Roster\EventRows;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * The teams of one event through the token API (#659): the console's team
 * page (`Admin\TeamController`) over the same Actions and finder Queries. Reading
 * takes `staffing.view-roster`, writing `staffing.manage-teams`; both are the
 * Query's and the Action's own check, so a controller here only dispatches.
 */
final class TeamApiController
{
    use ResolvesEventRows;

    #[Endpoint(summary: 'List the teams of an event')]
    #[Returns(list: true, data: RosterTeamData::class)]
    public function index(Request $request, string $event, ActionDispatcher $dispatcher): JsonResponse
    {
        $summary = $this->summary($request, $dispatcher, $event);

        $page = $dispatcher->query(RosterQuery::class, $summary)
            ->orderBy('id')
            ->cursorPaginate(max(1, min((int) $request->query('limit', 50), 200)));

        return ListEnvelope::from($page, fn (Team $team): array => RosterTeamData::fromTeam($team)->toArray());
    }

    #[Endpoint(summary: 'Create a team at an event', errors: ['validation_failed'], request: TeamInput::class)]
    #[Returns(data: RosterTeamData::class, status: 201)]
    public function store(Request $request, string $event, ActionDispatcher $dispatcher): JsonResponse
    {
        $summary = $this->summary($request, $dispatcher, $event);
        $input = TeamInput::validateAndCreate($request->all());

        try {
            /** @var Team $team */
            $team = $dispatcher->dispatch(CreateTeam::class, $summary, $input->name, $input->area, $input->requiresApproval);
        } catch (TeamNameTaken $refusal) {
            throw Refusals::validation($refusal) ?? $refusal;
        }

        return response()->json(['data' => $this->data($dispatcher, $summary, $team)->toArray()], 201);
    }

    #[Endpoint(summary: 'Change a team\'s name, area or approval mode', errors: ['validation_failed'], request: TeamInput::class)]
    #[Returns(data: RosterTeamData::class)]
    public function update(Request $request, string $event, string $team, ActionDispatcher $dispatcher): JsonResponse
    {
        $summary = $this->summary($request, $dispatcher, $event);
        $model = (new EventRows($dispatcher))->team($summary, $team);
        $input = TeamInput::validateAndCreate($request->all());

        try {
            $model = $dispatcher->dispatch(UpdateTeam::class, $model, $input->name, $input->area, $input->requiresApproval);
        } catch (TeamNameTaken $refusal) {
            throw Refusals::validation($refusal) ?? $refusal;
        }

        return response()->json(['data' => $this->data($dispatcher, $summary, $model)->toArray()]);
    }

    #[Endpoint(summary: 'Delete a team that has no shifts', errors: ['in_use'], noContent: true)]
    public function destroy(Request $request, string $event, string $team, ActionDispatcher $dispatcher): Response
    {
        $summary = $this->summary($request, $dispatcher, $event);

        try {
            $dispatcher->dispatch(DeleteTeam::class, (new EventRows($dispatcher))->team($summary, $team));
        } catch (TeamHasShifts) {
            throw new ConflictHttpException('in_use');
        }

        return response()->noContent();
    }

    /**
     * The team as `RosterQuery` reads it, with its shift count.
     */
    private function data(ActionDispatcher $dispatcher, EventSummary $summary, Team $team): RosterTeamData
    {
        return RosterTeamData::fromTeam($dispatcher->query(RosterQuery::class, $summary)->whereKey($team->id)->firstOrFail());
    }
}
