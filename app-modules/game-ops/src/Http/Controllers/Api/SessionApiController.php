<?php

declare(strict_types=1);

namespace Konventix\GameOps\Http\Controllers\Api;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Konventix\GameOps\Actions\AbandonSession;
use Konventix\GameOps\Actions\AcquireServer;
use Konventix\GameOps\Actions\AttachManualServer;
use Konventix\GameOps\Actions\ConfigureAnyway;
use Konventix\GameOps\Actions\ReleaseServer;
use Konventix\GameOps\Actions\RetrySession;
use Konventix\GameOps\Data\AttachServerData;
use Konventix\GameOps\Data\ManualServerInput;
use Konventix\GameOps\Data\SessionApiData;
use Konventix\GameOps\Data\SessionApiRowData;
use Konventix\GameOps\Data\SessionConfirmData;
use Konventix\GameOps\Data\StaticServerPick;
use Konventix\GameOps\Enums\MatchSessionState;
use Konventix\GameOps\Http\Controllers\Api\Concerns\ResolvesBrand;
use Konventix\GameOps\Models\MatchSession;
use Konventix\GameOps\Queries\SessionDetailQuery;
use Konventix\GameOps\Queries\SessionsQuery;
use Konventix\GameOps\Sessions\DeskActions;
use Konventix\GameOps\Sessions\ServerTimeLimit;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Http\Api\Attributes\Endpoint;
use Konventix\Platform\Http\Api\Attributes\Returns;
use Konventix\Platform\Http\Api\ListEnvelope;

/**
 * The desk's GameOps sessions through the token API (#751): the console's list,
 * session page and six buttons (`Admin\SessionAdminController`) over the same
 * Queries, Actions and `DeskActions`. A controller here only dispatches and
 * answers. Reads need `game-ops.view-sessions`, the buttons
 * `game-ops.operate-sessions`; a session of another brand is a 404.
 *
 * These buttons spend real servers, so they are API only (no MCP tool) and none
 * is `dryRunSafe`: each one queues work that calls the provider or TMT2 after
 * the commit, and a dry run is not allowed to promise that nothing leaves.
 *
 * The request never talks to the provider. `AcquireServer`, `RetrySession` and
 * the rest only change rows and queue `RequestLease`, `ReleaseLease` and
 * friends after the commit, so the answer is the session as it stands
 * (`provisioning`, a server still to come) and an unreachable provider shows up
 * later as `failed` / `server_lost`, never as an error of this call. When a
 * lease request's answer is lost, the job records the lease id its key implies
 * before the next attempt, so a server that was created is returned and not
 * leaked; nothing here retries. A button pressed twice finds the session moved
 * on and answers 409: a second `:start` or `:retry` cannot ask for a second
 * server.
 */
final class SessionApiController
{
    use ResolvesBrand;

    #[Endpoint(summary: 'List the brand\'s match sessions by schedule, newest first; filter by state', query: ['state' => 'string', 'limit' => 'int'])]
    #[Returns(list: true, data: SessionApiRowData::class)]
    public function index(Request $request, ActionDispatcher $dispatcher): JsonResponse
    {
        $brand = $this->brand($request);
        $state = MatchSessionState::tryFrom((string) $request->query('state'));

        $page = $dispatcher->query(SessionsQuery::class, [(string) $brand->getKey()], ['state' => $state?->value])
            ->orderByDesc('game_ops_match_sessions.scheduled_at')
            ->orderByDesc('game_ops_match_sessions.id')
            ->cursorPaginate(max(1, min((int) $request->query('limit', 50), 200)));

        return ListEnvelope::from($page, fn (MatchSession $session): array => SessionApiRowData::ofRow($session)->toArray());
    }

    #[Endpoint(summary: 'Read a session: state, sides, servers used and the buttons the caller may press now (actions)')]
    #[Returns(data: SessionApiData::class)]
    public function show(Request $request, string $session, ActionDispatcher $dispatcher, ServerTimeLimit $limit): JsonResponse
    {
        return $this->answer($this->session($request, $dispatcher, $session), $dispatcher, $limit);
    }

    #[Endpoint(summary: 'Ask for a server for a waiting session, from its mode\'s provisioning: a Spawnpoint lease, or a free catalogue server (422 when none is free)', errors: ['validation_failed', 'http_409'])]
    #[Returns(data: SessionApiData::class)]
    public function start(Request $request, string $session, ActionDispatcher $dispatcher, ServerTimeLimit $limit): JsonResponse
    {
        return $this->command($request, $session, $dispatcher, $limit, 'start', AcquireServer::class, static fn (MatchSession $model): mixed => $dispatcher->dispatch(AcquireServer::class, $model));
    }

    #[Endpoint(summary: 'Retry a failed session: a lease it holds goes back and a new server is asked for; a catalogue or hand-run server it holds is kept and the match is set up on it again', errors: ['validation_failed', 'http_409'])]
    #[Returns(data: SessionApiData::class)]
    public function retry(Request $request, string $session, ActionDispatcher $dispatcher, ServerTimeLimit $limit): JsonResponse
    {
        return $this->command($request, $session, $dispatcher, $limit, 'retry', RetrySession::class, static fn (MatchSession $model): mixed => $dispatcher->dispatch(RetrySession::class, $model));
    }

    #[Endpoint(
        summary: 'Run the match on a hand-run server: a catalogue server by staticServerId, or host, port and rconPassword. Passwords are write-only',
        errors: ['validation_failed', 'http_409'],
        request: AttachServerData::class,
    )]
    #[Returns(data: SessionApiData::class)]
    public function manualServer(Request $request, string $session, ActionDispatcher $dispatcher, ServerTimeLimit $limit): JsonResponse
    {
        // A catalogue pick posts only the server's id, a typed server all of its
        // details: validated by the console's own inputs, after the capability.
        return $this->command($request, $session, $dispatcher, $limit, 'manualServer', AttachManualServer::class, static function (MatchSession $model) use ($request, $dispatcher): mixed {
            if ($request->filled('staticServerId')) {
                return $dispatcher->dispatch(AttachManualServer::class, $model, null, StaticServerPick::validateAndCreate($request->only('staticServerId'))->staticServerId);
            }

            return $dispatcher->dispatch(AttachManualServer::class, $model, ManualServerInput::validateAndCreate($request->all()));
        });
    }

    #[Endpoint(summary: 'Set a session up without the Steam accounts that are missing; only after it failed on exactly that', errors: ['http_409'])]
    #[Returns(data: SessionApiData::class)]
    public function configureAnyway(Request $request, string $session, ActionDispatcher $dispatcher, ServerTimeLimit $limit): JsonResponse
    {
        return $this->command($request, $session, $dispatcher, $limit, 'configureAnyway', ConfigureAnyway::class, static fn (MatchSession $model): mixed => $dispatcher->dispatch(ConfigureAnyway::class, $model));
    }

    #[Endpoint(summary: 'Give the session\'s server back; the session then fails server_lost. While it is live, confirmed must be true', errors: ['validation_failed', 'http_409'], request: SessionConfirmData::class)]
    #[Returns(data: SessionApiData::class)]
    public function release(Request $request, string $session, ActionDispatcher $dispatcher, ServerTimeLimit $limit): JsonResponse
    {
        return $this->command($request, $session, $dispatcher, $limit, 'release', ReleaseServer::class, static function (MatchSession $model) use ($request, $dispatcher): mixed {
            DeskActions::requireConfirmationWhileLive($model, SessionConfirmData::validateAndCreate($request->all())->confirmed);

            return $dispatcher->dispatch(ReleaseServer::class, $model);
        });
    }

    #[Endpoint(summary: 'Give up on a session: it is cancelled, its server goes back and the match is no longer automated. While it is live, confirmed must be true', errors: ['validation_failed', 'http_409'], request: SessionConfirmData::class)]
    #[Returns(data: SessionApiData::class)]
    public function abandon(Request $request, string $session, ActionDispatcher $dispatcher, ServerTimeLimit $limit): JsonResponse
    {
        return $this->command($request, $session, $dispatcher, $limit, 'abandon', AbandonSession::class, static function (MatchSession $model) use ($request, $dispatcher): mixed {
            DeskActions::requireConfirmationWhileLive($model, SessionConfirmData::validateAndCreate($request->all())->confirmed);

            return $dispatcher->dispatch(AbandonSession::class, $model);
        });
    }

    /**
     * Find, check the state still allows the button, run, answer the session as
     * it stands. A session that has moved on is a 409 with a fixed sentence,
     * never a 500 and never an exception's text.
     *
     * @param  'start'|'retry'|'manualServer'|'configureAnyway'|'release'|'abandon'  $affordance
     * @param  class-string  $action
     * @param  Closure(MatchSession): mixed  $run
     */
    private function command(Request $request, string $session, ActionDispatcher $dispatcher, ServerTimeLimit $limit, string $affordance, string $action, Closure $run): JsonResponse
    {
        $model = $this->session($request, $dispatcher, $session);

        // The capability first: a caller who may not press the button learns nothing about the session's state.
        $dispatcher->assertAllowed($action, $model);

        abort_unless(DeskActions::run($model, $affordance, $run), 409, __('This session has moved on. Reload and try again.'));

        return $this->answer($this->session($request, $dispatcher, $session), $dispatcher, $limit);
    }

    /**
     * A session of the path's brand through the console's own finder
     * (`SessionDetailQuery`); another brand's is a 404.
     */
    private function session(Request $request, ActionDispatcher $dispatcher, string $session): MatchSession
    {
        $brandId = (string) $this->brand($request)->getKey();
        abort_unless(Str::isUlid($session), 404);

        /** @var MatchSession|null $model */
        $model = $dispatcher->query(SessionDetailQuery::class, [$brandId])->whereKey($session)->first();

        abort_if($model === null, 404);

        return $model;
    }

    private function answer(MatchSession $session, ActionDispatcher $dispatcher, ServerTimeLimit $limit): JsonResponse
    {
        $current = $session->currentDeployment();
        $data = SessionApiData::ofSession($session, $current, $limit->reached($session, $current), DeskActions::available($dispatcher, $session, $current));

        return response()->json(['data' => $data->toArray()]);
    }
}
