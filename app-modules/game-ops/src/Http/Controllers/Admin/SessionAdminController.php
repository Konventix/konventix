<?php

declare(strict_types=1);

namespace Konventix\GameOps\Http\Controllers\Admin;

use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;
use Konventix\GameOps\Actions\AbandonSession;
use Konventix\GameOps\Actions\AcquireServer;
use Konventix\GameOps\Actions\AttachManualServer;
use Konventix\GameOps\Actions\ConfigureAnyway;
use Konventix\GameOps\Actions\ReleaseServer;
use Konventix\GameOps\Actions\RetrySession;
use Konventix\GameOps\Data\ManualServerInput;
use Konventix\GameOps\Data\SessionDetailData;
use Konventix\GameOps\Data\SessionRowData;
use Konventix\GameOps\Data\StaticServerOptionData;
use Konventix\GameOps\Data\StaticServerPick;
use Konventix\GameOps\Enums\MatchSessionState;
use Konventix\GameOps\Http\Controllers\Admin\Concerns\ScopesToOperator;
use Konventix\GameOps\Models\MatchSession;
use Konventix\GameOps\Queries\SessionDetailQuery;
use Konventix\GameOps\Queries\SessionsQuery;
use Konventix\GameOps\Queries\StaticServerOptionsQuery;
use Konventix\GameOps\Servers\ServerPoolBusy;
use Konventix\GameOps\Sessions\DeskActions;
use Konventix\GameOps\Sessions\ServerTimeLimit;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Http\Concerns\HasDataTableQuery;
use Konventix\Platform\Operators\ConsoleEventSources;
use Konventix\Platform\Operators\ConsoleScope;
use Konventix\Platform\Operators\ConsoleSelectionClass;
use Konventix\Platform\Operators\SelectionClass;

/**
 * The desk's GameOps sessions (spec §11, D-GOP-15). Dispatcher-only: reads
 * are Queries, writes are AuthorizingActions, the buttons come from
 * `$dispatcher->can()` together with what the session's state allows
 * (`DeskAffordances`). No gate check and no model query in this class — the
 * module's architecture test holds it to that.
 *
 * Release and abandon on a `live` session need `confirmed` in the request:
 * after a match went live its server is given back only on a desk
 * confirmation (the reclaim rule, spec §4.5). The page asks with
 * `useConfirm()`; the server refuses an unconfirmed request either way.
 */
#[ConsoleSelectionClass(SelectionClass::EventBound)]
final class SessionAdminController
{
    use HasDataTableQuery;
    use ScopesToOperator;

    /**
     * The list. `?match=<competition match ULID>` is the tournament desk's
     * badge link (C4, RUN-17): the match's session opens directly when the
     * viewer may see it, the empty list otherwise.
     */
    public function index(Request $request, ActionDispatcher $dispatcher, ConsoleScope $scope, ConsoleEventSources $events): Response|RedirectResponse
    {
        $brandIds = $this->operatorBrandIds();
        $filters = $this->filtersOf($request);
        $sessions = $dispatcher->query(SessionsQuery::class, $brandIds, $filters);

        // After the capability: a person without it is told 403, not 404.
        abort_if($brandIds === [], 404);

        if ($filters['match'] !== null) {
            $matched = (clone $sessions)->limit(2)->pluck('game_ops_match_sessions.id');

            if ($matched->count() === 1) {
                return redirect()->route('admin.game-ops.sessions.show', ['session' => (string) $matched->first()]);
            }
        }

        $perPage = $this->resolvePerPage($request);
        $sort = $this->resolveSort($request, allowedSorts: ['scheduled_at', 'state'], default: 'scheduled_at');

        $page = $sessions
            ->orderBy('game_ops_match_sessions.'.$sort['column'], $sort['direction'])
            ->orderBy('game_ops_match_sessions.id')
            ->paginate($perPage)
            ->withQueryString();

        $brandNames = $scope->brandNames();
        $eventOptions = $this->eventOptions($events, null);
        $eventNames = array_column($eventOptions, 'name', 'id');

        return Inertia::render('admin/game-ops/sessions/Index', [
            'sessions' => $page->through(fn (MatchSession $session): array => SessionRowData::ofRow(
                $session,
                $brandNames[$session->brand_id] ?? '—',
                $eventNames[$session->event_id] ?? null,
            )->toArray()),
            'brands' => $this->operatorBrandOptions(),
            'events' => $this->eventOptions($events, $filters['brand']),
            'filters' => $this->currentFilters($request, $sort, $perPage, [
                'brand' => $filters['brand'],
                'event' => $filters['event'],
                'state' => $filters['state'],
            ]),
        ]);
    }

    public function show(string $session, ActionDispatcher $dispatcher, ConsoleEventSources $events, ServerTimeLimit $limit): Response
    {
        $model = $this->findSession($dispatcher, $session);
        $current = $model->currentDeployment();
        $can = DeskActions::available($dispatcher, $model, $current);
        $eventNames = array_column($this->eventOptions($events, $model->brand_id), 'name', 'id');
        // The picker's servers, for a desk that may attach one: the read needs
        // `operate-sessions`, and a viewer still gets the page without it.
        $staticServers = $can['manualServer']
            ? StaticServerOptionData::ofModels($dispatcher->query(StaticServerOptionsQuery::class, (string) $model->brand_id, (string) $model->game_id)->get())
            : [];

        return Inertia::render('admin/game-ops/sessions/Show', [
            'session' => SessionDetailData::ofSession($model, $eventNames[$model->event_id] ?? null, $current, $limit->reached($model, $current))->toArray(),
            'can' => $can,
            'staticServers' => $staticServers,
            'live' => $model->state === MatchSessionState::Live,
        ]);
    }

    public function start(string $session, ActionDispatcher $dispatcher): RedirectResponse
    {
        return $this->act($dispatcher, $session, 'start', static fn (MatchSession $model): mixed => $dispatcher->dispatch(AcquireServer::class, $model), __('Server requested.'));
    }

    public function retry(string $session, ActionDispatcher $dispatcher): RedirectResponse
    {
        return $this->act($dispatcher, $session, 'retry', static fn (MatchSession $model): mixed => $dispatcher->dispatch(RetrySession::class, $model), __('Trying again with a new server.'));
    }

    public function manualServer(Request $request, string $session, ActionDispatcher $dispatcher): RedirectResponse
    {
        // A catalogue pick posts only the server's id (spec B12): the address
        // and the passwords are copied server-side, never typed or sent back.
        // Validated before anything is looked up, like the typed form.
        if ($request->filled('staticServerId')) {
            $pick = StaticServerPick::validateAndCreate($request->only('staticServerId'));

            return $this->act($dispatcher, $session, 'manualServer', static fn (MatchSession $model): mixed => $dispatcher->dispatch(AttachManualServer::class, $model, null, $pick->staticServerId), __('Manual server attached. The match is being set up on it.'));
        }

        // Validated before anything is looked up, so a refused form never
        // touches the session — and `dontFlash` keeps both passwords out
        // of the old input (bootstrap/app.php).
        $input = ManualServerInput::validateAndCreate($request->all());

        return $this->act($dispatcher, $session, 'manualServer', static fn (MatchSession $model): mixed => $dispatcher->dispatch(AttachManualServer::class, $model, $input), __('Manual server attached. The match is being set up on it.'));
    }

    public function configureAnyway(string $session, ActionDispatcher $dispatcher): RedirectResponse
    {
        return $this->act($dispatcher, $session, 'configureAnyway', static fn (MatchSession $model): mixed => $dispatcher->dispatch(ConfigureAnyway::class, $model), __('Setting the match up without the missing Steam accounts.'));
    }

    public function release(Request $request, string $session, ActionDispatcher $dispatcher): RedirectResponse
    {
        return $this->act($dispatcher, $session, 'release', function (MatchSession $model) use ($request, $dispatcher): mixed {
            DeskActions::requireConfirmationWhileLive($model, $request->boolean('confirmed'));

            return $dispatcher->dispatch(ReleaseServer::class, $model);
        }, __('Server released.'));
    }

    public function abandon(Request $request, string $session, ActionDispatcher $dispatcher): RedirectResponse
    {
        return $this->act($dispatcher, $session, 'abandon', function (MatchSession $model) use ($request, $dispatcher): mixed {
            DeskActions::requireConfirmationWhileLive($model, $request->boolean('confirmed'));

            return $dispatcher->dispatch(AbandonSession::class, $model);
        }, __('Session abandoned. The match is no longer automated.'));
    }

    /**
     * The list's resolved filters: brand and event default from the console
     * selection (`all` clears one), state is one of the session states, and
     * the search term is trimmed. A `match` ULID replaces all of them.
     *
     * @return array{brand: string|null, event: string|null, state: string|null, search: string|null, match: string|null}
     */
    private function filtersOf(Request $request): array
    {
        // The desk badge's link names one match exactly: the console's
        // brand and event selection must not hide its session (C4).
        $match = $request->string('match')->trim()->toString();

        if (Str::isUlid($match)) {
            return ['brand' => null, 'event' => null, 'state' => null, 'search' => null, 'match' => $match];
        }

        $brand = $this->resolveBrandFilter($request);
        $state = $this->resolveFilters($request, [
            // map-ok: the state values the filter accepts, handed to `resolveFilters`; nothing is serialized here.
            'state' => array_map(static fn (MatchSessionState $case): string => $case->value, MatchSessionState::cases()),
        ]);

        return [
            'brand' => $brand,
            'event' => $this->resolveEventFilter($request, $brand),
            'state' => $state['state'],
            'search' => $request->filled('search') ? $request->string('search')->trim()->toString() : null,
            'match' => null,
        ];
    }

    /**
     * Find, check the state still allows the button, run, report. A state
     * the session has meanwhile left — or one the Action's own transition
     * guard refuses — becomes an error toast on the session page, never a
     * 500: two desk members pressing at once is normal on event day.
     *
     * @param  'start'|'retry'|'manualServer'|'configureAnyway'|'release'|'abandon'  $affordance
     * @param  Closure(MatchSession): mixed  $run
     */
    private function act(ActionDispatcher $dispatcher, string $session, string $affordance, Closure $run, string $done): RedirectResponse
    {
        $model = $this->findSession($dispatcher, $session);
        $back = to_route('admin.game-ops.sessions.show', $model->getKey());

        try {
            $ran = DeskActions::run($model, $affordance, $run);
        } catch (ServerPoolBusy $busy) {
            // A catalogue mode with every server taken (A5, #783): nothing
            // changed, so say what to wait for instead of a form error.
            Inertia::flash('toast', ['type' => 'error', 'message' => (string) collect($busy->errors())->flatten()->first()]);

            return $back;
        }

        if (! $ran) {
            Inertia::flash('toast', ['type' => 'error', 'message' => __('This session has moved on. Reload and try again.')]);

            return $back;
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => $done]);

        return $back;
    }

    /**
     * The session, if the console user may see its brand; a visible brand
     * with GameOps off answers the "module not enabled" page (#420), any
     * other brand 404 (ADR-0029).
     */
    private function findSession(ActionDispatcher $dispatcher, string $session): MatchSession
    {
        /** @var MatchSession|null $model */
        $model = $dispatcher->query(SessionDetailQuery::class, app(ConsoleScope::class)->brandIds())
            ->whereKey($session)
            ->first();

        abort_if($model === null, 404);

        $this->ensureOperatorOwns($model);

        return $model;
    }

    /**
     * Events the console knows (`ConsoleEventSources`), narrowed to the
     * brands this user may see with GameOps on. GameOps keeps no event
     * projection of its own: it only needs names here.
     *
     * @return list<array{id: string, name: string, brandId: string}>
     */
    private function eventOptions(ConsoleEventSources $events, ?string $brandId): array
    {
        $brands = $this->operatorBrandIds();

        return array_values(array_filter(
            $events->eventsFor($brandId),
            static fn (array $event): bool => in_array($event['brandId'], $brands, true),
        ));
    }
}
