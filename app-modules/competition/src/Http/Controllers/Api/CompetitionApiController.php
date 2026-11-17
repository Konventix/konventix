<?php

declare(strict_types=1);

namespace Konventix\Competition\Http\Controllers\Api;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Konventix\Competition\Actions\CancelCompetition;
use Konventix\Competition\Actions\CloseSignup;
use Konventix\Competition\Actions\CreateCompetition;
use Konventix\Competition\Actions\FinishCompetition;
use Konventix\Competition\Actions\PublishCompetition;
use Konventix\Competition\Actions\ReopenSignup;
use Konventix\Competition\Actions\StartCompetition;
use Konventix\Competition\Actions\UnpublishCompetition;
use Konventix\Competition\Actions\UpdateCompetition;
use Konventix\Competition\Api\CompetitionAssembler;
use Konventix\Competition\Data\CompetitionApiData;
use Konventix\Competition\Data\CompetitionData;
use Konventix\Competition\Enums\CompetitionStatus;
use Konventix\Competition\Exceptions\IllegalCompetitionStateTransitionException;
use Konventix\Competition\Http\Controllers\Api\Concerns\ResolvesPlanningRows;
use Konventix\Competition\Models\Competition;
use Konventix\Competition\Queries\CompetitionsAdminQuery;
use Konventix\Competition\Support\BrandEvents;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Http\Api\Attributes\Endpoint;
use Konventix\Platform\Http\Api\Attributes\Returns;
use Konventix\Platform\Http\Api\ListEnvelope;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * A brand's competitions through the token API (#666): the console's
 * competition pages (`Admin\CompetitionAdminController`) over the same finder
 * Query, `CompetitionData` and Actions. Reading takes
 * `competition.view-competitions`, writing `competition.manage-competitions`;
 * both are the Query's and the Action's own check, so a controller here only
 * dispatches and maps.
 *
 * The console's one `/transition` is seven endpoints here, each with its own
 * honest effect: publish (`draft` to `published`), unpublish (`published` back
 * to `draft`), close signup, reopen it, start, finish (#687) and cancel. Every
 * lifecycle write that the table refuses is a 409 naming where the competition stands; start and reopen have
 * preconditions beyond the table (a drawn stage, no incomplete roster, no
 * drawn bracket to reopen over), and their 409 says which one failed.
 *
 * Mail: none of the seven sends any (a finish only closes the competition's chat room). Two of them can arm the scheduler's one
 * "signup closes soon" reminder (`competition:signup-tick`,
 * `RemindSignupClosing`): a republish and a reopen put the competition on
 * `Published`, and when its close date is then less than 24 hours away and no
 * reminder was ever stamped, the next tick mails the captains of incomplete
 * teams and the interested who play for no team. Closing signup withdraws and
 * mails nobody; the system withdrawal mail belongs to a lost ticket.
 *
 * A dry run discards the writes with their transaction and every event that
 * follows the commit (the read models in Agenda, Sponsoring and Resources, the
 * board's refresh, the audit entry, the release of ticket locks and the
 * retraction of announced matches), so it sends and records nothing.
 */
final class CompetitionApiController
{
    use ResolvesPlanningRows;

    #[Endpoint(summary: 'List the brand\'s competitions, by creation', query: ['event' => 'string', 'status' => 'string', 'search' => 'string'])]
    #[Returns(list: true, data: CompetitionApiData::class)]
    public function index(Request $request, ActionDispatcher $dispatcher, CompetitionAssembler $assembler): JsonResponse
    {
        $brandId = (string) $this->brand($request)->getKey();
        $filters = $request->validate([
            'event' => ['nullable', 'ulid'],
            'status' => ['nullable', Rule::enum(CompetitionStatus::class)],
            'search' => ['nullable', 'string', 'max:255'],
        ]);

        $page = $dispatcher->query(CompetitionsAdminQuery::class, [$brandId], $filters['search'] ?? null)
            ->when(isset($filters['event']), fn ($query) => $query->where('event_id', $filters['event']))
            ->when(isset($filters['status']), fn ($query) => $query->where('status', $filters['status']))
            ->orderBy('id')
            ->cursorPaginate(max(1, min((int) $request->query('limit', 50), 200)));

        $rows = collect($assembler->rows($page->items()))->keyBy('id');

        return ListEnvelope::from($page, fn (Competition $competition): array => $rows[$competition->getKey()]->toArray());
    }

    #[Endpoint(summary: 'Read one competition with its first stage')]
    #[Returns(data: CompetitionApiData::class)]
    public function show(Request $request, string $competition, ActionDispatcher $dispatcher, CompetitionAssembler $assembler): JsonResponse
    {
        return response()->json(['data' => $assembler->one($this->competition($request, $dispatcher, $competition))->toArray()]);
    }

    #[Endpoint(summary: 'Create a draft competition with its first stage; stageSettings.best_of (1 to 99) sets the first stage\'s best-of, and total_rounds, group_size and group_count its Swiss and group shape; a Swiss stage also takes late_entry_until_round (2 or more, null for off), missed_round_points (0 or 0.5) and allow_draws', errors: ['validation_failed'], request: CompetitionData::class)]
    #[Returns(data: CompetitionApiData::class, status: 201)]
    public function store(Request $request, ActionDispatcher $dispatcher, CompetitionAssembler $assembler, BrandEvents $events): JsonResponse
    {
        $brandId = (string) $this->brand($request)->getKey();
        $data = CompetitionData::validateAndCreate($request->all());
        $events->ensureKnown($brandId, $data->eventId);

        /** @var Competition $competition */
        $competition = $dispatcher->dispatch(CreateCompetition::class, $brandId, $data);

        return response()->json(['data' => $assembler->one($competition)->toArray()], 201);
    }

    #[Endpoint(summary: 'Replace a competition\'s settings and first stage (stageSettings as on create; best_of, total_rounds and the group shape are frozen once the bracket is drawn, the Swiss late-entry settings and allow_draws are not)', errors: ['validation_failed'], request: CompetitionData::class)]
    #[Returns(data: CompetitionApiData::class)]
    public function update(Request $request, string $competition, ActionDispatcher $dispatcher, CompetitionAssembler $assembler, BrandEvents $events): JsonResponse
    {
        $model = $this->competition($request, $dispatcher, $competition);
        $data = CompetitionData::validateAndCreate($request->all());
        $events->ensureKnown($model->brand_id, $data->eventId);

        /** @var Competition $model */
        $model = $dispatcher->dispatch(UpdateCompetition::class, $model, $data);

        return response()->json(['data' => $assembler->one($model)->toArray()]);
    }

    #[Endpoint(summary: 'Publish a draft competition: its page goes public', errors: ['http_409'])]
    #[Returns(data: CompetitionApiData::class)]
    public function publish(Request $request, string $competition, ActionDispatcher $dispatcher, CompetitionAssembler $assembler): JsonResponse
    {
        return $this->moved($request, $competition, $dispatcher, $assembler, PublishCompetition::class, 'published');
    }

    #[Endpoint(summary: 'Take a published competition back to a draft', errors: ['http_409'])]
    #[Returns(data: CompetitionApiData::class)]
    public function unpublish(Request $request, string $competition, ActionDispatcher $dispatcher, CompetitionAssembler $assembler): JsonResponse
    {
        return $this->moved($request, $competition, $dispatcher, $assembler, UnpublishCompetition::class, 'unpublished');
    }

    #[Endpoint(summary: 'Close signup of a published competition, ahead of its window\'s end', errors: ['http_409'])]
    #[Returns(data: CompetitionApiData::class)]
    public function closeSignup(Request $request, string $competition, ActionDispatcher $dispatcher, CompetitionAssembler $assembler): JsonResponse
    {
        return $this->moved($request, $competition, $dispatcher, $assembler, CloseSignup::class, 'closed for signup', CompetitionStatus::Published);
    }

    #[Endpoint(summary: 'Put a competition whose signup is closed back on signup; refused over a drawn bracket', errors: ['http_409'])]
    #[Returns(data: CompetitionApiData::class)]
    public function reopenSignup(Request $request, string $competition, ActionDispatcher $dispatcher, CompetitionAssembler $assembler): JsonResponse
    {
        return $this->moved($request, $competition, $dispatcher, $assembler, ReopenSignup::class, 'reopened for signup', CompetitionStatus::SignupClosed);
    }

    #[Endpoint(summary: 'Start a competition whose signup is closed and whose first stage is drawn', errors: ['http_409'])]
    #[Returns(data: CompetitionApiData::class)]
    public function start(Request $request, string $competition, ActionDispatcher $dispatcher, CompetitionAssembler $assembler): JsonResponse
    {
        return $this->moved($request, $competition, $dispatcher, $assembler, StartCompetition::class, 'started', CompetitionStatus::SignupClosed);
    }

    #[Endpoint(summary: 'Finish a running competition: standings are final; refused while its last stage is still being played', errors: ['http_409'])]
    #[Returns(data: CompetitionApiData::class)]
    public function finish(Request $request, string $competition, ActionDispatcher $dispatcher, CompetitionAssembler $assembler): JsonResponse
    {
        return $this->moved($request, $competition, $dispatcher, $assembler, FinishCompetition::class, 'finished', CompetitionStatus::Running);
    }

    #[Endpoint(summary: 'Call a competition off; the page stays, marked cancelled', errors: ['http_409'])]
    #[Returns(data: CompetitionApiData::class)]
    public function cancel(Request $request, string $competition, ActionDispatcher $dispatcher, CompetitionAssembler $assembler): JsonResponse
    {
        return $this->moved($request, $competition, $dispatcher, $assembler, CancelCompetition::class, 'cancelled');
    }

    /**
     * One lifecycle arrow: the Action that owns it, and its table's refusal as
     * a 409 that says where the competition stands (a script cannot read a
     * form error). The sentence is English like every problem detail of the API.
     * A move refused from the state it starts from (`$from`) is refused by a
     * precondition, and answers with the Action's own reason, the one the
     * console shows.
     *
     * @param  class-string  $action
     */
    private function moved(Request $request, string $competition, ActionDispatcher $dispatcher, CompetitionAssembler $assembler, string $action, string $verb, ?CompetitionStatus $from = null): JsonResponse
    {
        $model = $this->competition($request, $dispatcher, $competition);

        try {
            $model = $dispatcher->dispatch($action, $model);
        } catch (IllegalCompetitionStateTransitionException $e) {
            $standing = $model->refresh()->status;

            throw new ConflictHttpException($standing === $from
                ? $e->getMessage()
                : sprintf('The competition is %s; it cannot be %s.', $standing->value, $verb));
        }

        return response()->json(['data' => $assembler->one($model)->toArray()]);
    }
}
