<?php

declare(strict_types=1);

namespace Konventix\GameOps\Http\Controllers\Admin;

use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Konventix\GameOps\Actions\DeleteStaticServer;
use Konventix\GameOps\Actions\SaveStaticServer;
use Konventix\GameOps\Actions\ToggleStaticServer;
use Konventix\GameOps\Data\GameOptionData;
use Konventix\GameOps\Data\ServerEventOptionData;
use Konventix\GameOps\Data\ServerHistoryData;
use Konventix\GameOps\Data\StaticServerInput;
use Konventix\GameOps\Data\StaticServerRowData;
use Konventix\GameOps\Http\Controllers\Admin\Concerns\ScopesToOperator;
use Konventix\GameOps\Models\StaticServer;
use Konventix\GameOps\Queries\ServerGamesQuery;
use Konventix\GameOps\Queries\ServerHistoryQuery;
use Konventix\GameOps\Queries\StaticServersQuery;
use Konventix\GameOps\Status\ServerStatusStore;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Http\Concerns\HasDataTableQuery;
use Konventix\Platform\Operators\ConsoleEventSources;
use Konventix\Platform\Operators\ConsoleScope;
use Konventix\Platform\Operators\ConsoleSelectionClass;
use Konventix\Platform\Operators\SelectionClass;
use Konventix\Platform\Rules\VisibleBrand;

/**
 * Operator console: a brand's static server catalogue (spec B12, "Game
 * servers"). Dispatcher-only (D-GOP-15): reads go through
 * `StaticServersQuery` and `ServerGamesQuery`, writes through
 * `SaveStaticServer`, `ToggleStaticServer` and `DeleteStaticServer`. Nothing
 * here checks a gate or touches a model's query builder — the architecture
 * test reads this file for exactly that. The secrets are write-only: the
 * rows say whether each is set, never what it is. The event list for the
 * assignment picker is the console's own (`ConsoleEventSources`), narrowed to
 * the brands GameOps is on for (#760).
 */
#[ConsoleSelectionClass(SelectionClass::BrandBound)]
final class StaticServerAdminController
{
    use HasDataTableQuery;
    use ScopesToOperator;

    /** The history ranges the console offers, as relative-time modifiers. */
    private const array HISTORY_RANGES = ['6h' => '6 hours', '24h' => '24 hours', '7d' => '7 days', '30d' => '30 days'];

    public function index(Request $request, ActionDispatcher $dispatcher, ConsoleScope $scope, ConsoleEventSources $events, ServerStatusStore $statuses): Response
    {
        $brandIds = $this->operatorBrandIds();
        $servers = $dispatcher->query(StaticServersQuery::class, $brandIds);
        $games = $dispatcher->query(ServerGamesQuery::class, $brandIds);

        // After the capability: a person without it is told 403, not 404.
        abort_if($brandIds === [], 404);

        $perPage = $this->resolvePerPage($request);
        $sort = $this->resolveSort($request, allowedSorts: ['name', 'host', 'created_at'], default: 'name');
        $brand = $this->resolveBrandFilter($request);
        $brandNames = $scope->brandNames();

        $page = $servers
            ->when($brand !== null, fn ($query) => $query->forBrand($brand))
            ->when($request->filled('search'), function ($query) use ($request): void {
                $term = '%'.addcslashes($request->string('search')->trim()->toString(), '\\%_').'%';

                $query->where(fn ($inner) => $inner
                    ->where('game_ops_static_servers.name', 'ilike', $term)
                    ->orWhere('game_ops_static_servers.host', 'ilike', $term));
            })
            ->orderBy('game_ops_static_servers.'.$sort['column'], $sort['direction'])
            ->orderBy('game_ops_static_servers.id')
            ->paginate($perPage)
            ->withQueryString();

        // One cache read for the page: the list never queries a server (#760).
        $keys = [];

        foreach ($page->items() as $server) {
            $keys[] = 'static:'.$server->getKey();
        }

        $current = $statuses->many($keys);

        return Inertia::render('admin/game-ops/servers/Index', [
            'servers' => $page->through(fn (StaticServer $server): array => StaticServerRowData::ofModel($server, $brandNames, $current['static:'.$server->getKey()] ?? null)->toArray()),
            'brands' => $this->operatorBrandOptions(),
            'games' => GameOptionData::ofModels($games->get()),
            'events' => ServerEventOptionData::ofEvents(array_values(array_filter(
                $events->eventsFor(null),
                static fn (array $event): bool => in_array($event['brandId'], $brandIds, true),
            ))),
            'filters' => $this->currentFilters($request, $sort, $perPage, ['brand' => $brand]),
        ]);
    }

    /**
     * One catalogue server's status history (#760, D-GOP-24): the player
     * curve and the outages over a range (`range`: 6h, 24h, 7d or 30d). The
     * server is found through its Query like every other action here; the
     * samples come through `ServerHistoryQuery`, over the same brands.
     */
    public function history(Request $request, string $server, ActionDispatcher $dispatcher, ServerStatusStore $statuses): Response
    {
        $model = $this->findServer($dispatcher, $server);
        $range = $request->query('range');
        $range = is_string($range) && isset(self::HISTORY_RANGES[$range]) ? $range : '24h';

        $to = CarbonImmutable::now();
        $from = $to->modify('-'.self::HISTORY_RANGES[$range]);
        $samples = $dispatcher->query(ServerHistoryQuery::class, $this->operatorBrandIds(), 'static', (string) $model->getKey(), $from, $to)->get();

        return Inertia::render('admin/game-ops/servers/History', [
            'server' => ['id' => (string) $model->getKey(), 'name' => $model->name, 'host' => $model->host, 'port' => $model->port],
            'status' => $statuses->get('static:'.$model->getKey()),
            'history' => ServerHistoryData::ofSamples($samples, $from, $to),
            'range' => $range,
            'ranges' => array_keys(self::HISTORY_RANGES),
        ]);
    }

    public function store(Request $request, ActionDispatcher $dispatcher): RedirectResponse
    {
        $brandId = $request->validate(['brand_id' => ['required', 'ulid', new VisibleBrand]])['brand_id'];
        $this->ensureOperatorOwnsBrand($brandId);

        $dispatcher->dispatch(SaveStaticServer::class, $brandId, StaticServerInput::validateAndCreate($request->all()));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Server saved.')]);

        return to_route('admin.game-ops.servers.index');
    }

    public function update(Request $request, string $server, ActionDispatcher $dispatcher): RedirectResponse
    {
        $model = $this->findServer($dispatcher, $server);

        $saved = $dispatcher->dispatch(SaveStaticServer::class, $model->brand_id, StaticServerInput::validateAndCreate($request->all()), $model);

        // A secret dropped because the address moved is said out loud (#763):
        // otherwise the person finds a locked reply box and no reason.
        $dropped = $saved instanceof StaticServer ? $saved->secretsDropped : [];

        Inertia::flash('toast', match (true) {
            in_array('rcon_password', $dropped, true) => ['type' => 'warning', 'message' => __('Server saved. The address moved, so the stored RCON password was dropped: enter it again.')],
            in_array('server_password', $dropped, true) => ['type' => 'warning', 'message' => __('Server saved. The address moved, so the stored join password was dropped: enter it again.')],
            default => ['type' => 'success', 'message' => __('Server saved.')],
        });

        return to_route('admin.game-ops.servers.index');
    }

    public function toggle(Request $request, string $server, ActionDispatcher $dispatcher): RedirectResponse
    {
        $model = $this->findServer($dispatcher, $server);
        $enabled = $request->validate(['enabled' => ['required', 'boolean']])['enabled'];

        $dispatcher->dispatch(ToggleStaticServer::class, $model, (bool) $enabled);

        Inertia::flash('toast', ['type' => 'success', 'message' => $enabled ? __('Server enabled.') : __('Server disabled.')]);

        return to_route('admin.game-ops.servers.index');
    }

    public function destroy(string $server, ActionDispatcher $dispatcher): RedirectResponse
    {
        $model = $this->findServer($dispatcher, $server);

        $dispatcher->dispatch(DeleteStaticServer::class, $model);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Server deleted.')]);

        return to_route('admin.game-ops.servers.index');
    }

    /**
     * Through the Query, over every brand this user may see: a server
     * outside the scope is a 404, one of a visible brand with GameOps off is
     * the "module not enabled" page.
     */
    private function findServer(ActionDispatcher $dispatcher, string $server): StaticServer
    {
        /** @var StaticServer|null $model */
        $model = $dispatcher->query(StaticServersQuery::class, app(ConsoleScope::class)->brandIds())->whereKey($server)->first();

        abort_if($model === null, 404);

        $this->ensureOperatorOwns($model);

        return $model;
    }
}
