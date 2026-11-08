<?php

declare(strict_types=1);

namespace Konventix\GameOps\Http\Controllers\Api;

use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Str;
use Konventix\GameOps\Actions\DeleteStaticServer;
use Konventix\GameOps\Actions\SaveStaticServer;
use Konventix\GameOps\Actions\ToggleStaticServer;
use Konventix\GameOps\Data\ServerHistoryData;
use Konventix\GameOps\Data\StaticServerInput;
use Konventix\GameOps\Data\StaticServerRowData;
use Konventix\GameOps\Data\StaticServerToggleData;
use Konventix\GameOps\Http\Controllers\Api\Concerns\ResolvesBrand;
use Konventix\GameOps\Models\StaticServer;
use Konventix\GameOps\Queries\ServerHistoryQuery;
use Konventix\GameOps\Queries\StaticServersQuery;
use Konventix\GameOps\Status\ServerStatusStore;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Http\Api\Attributes\Endpoint;
use Konventix\Platform\Http\Api\Attributes\Returns;
use Konventix\Platform\Http\Api\ListEnvelope;
use Konventix\Platform\Models\Brand;

/**
 * A brand's static server catalogue through the token API (#751): the console's
 * list and dialogs (`Admin\StaticServerAdminController`) over the same Query and
 * Actions, all under `game-ops.manage-servers`. A server of another brand is a
 * 404.
 *
 * The passwords (`rconPassword`, `serverPassword`) are write-only: a save takes
 * them, an answer says only `rconPasswordSet` / `serverPasswordSet`. A blank or
 * missing one keeps the stored value, `clearRconPassword` / `clearServerPassword`
 * drop it, and a changed host or port drops a secret that was not sent again
 * (`SaveStaticServer`'s rule against repointing a stored password).
 *
 * Writes are database only, so they are `dryRunSafe`. No MCP tool for them:
 * they hold the passwords of real servers.
 */
final class StaticServerApiController
{
    use ResolvesBrand;

    #[Endpoint(summary: 'List the brand\'s static servers by name, with the match that holds each', query: ['limit' => 'int'])]
    #[Returns(list: true, data: StaticServerRowData::class)]
    public function index(Request $request, ActionDispatcher $dispatcher): JsonResponse
    {
        $brand = $this->brand($request);

        $page = $dispatcher->query(StaticServersQuery::class, [(string) $brand->getKey()])
            ->orderBy('game_ops_static_servers.name')
            ->orderBy('game_ops_static_servers.id')
            ->cursorPaginate(max(1, min((int) $request->query('limit', 50), 200)));

        return ListEnvelope::from($page, fn (StaticServer $server): array => StaticServerRowData::ofModel($server, [(string) $brand->getKey() => $brand->name], app(ServerStatusStore::class)->get('static:'.$server->getKey()))->toArray());
    }

    #[Endpoint(summary: 'Read a static server; its passwords are never returned, only whether each is set')]
    #[Returns(data: StaticServerRowData::class)]
    public function show(Request $request, string $server, ActionDispatcher $dispatcher): JsonResponse
    {
        return $this->answer($this->brand($request), $dispatcher, (string) $this->server($request, $dispatcher, $server)->getKey());
    }

    #[Endpoint(summary: 'Read a static server\'s status history: the player curve, the outages and the share of minutes it answered, over `hours` (1 to 720, default 24)', query: ['hours' => 'int'])]
    #[Returns(data: ServerHistoryData::class)]
    public function history(Request $request, string $server, ActionDispatcher $dispatcher): JsonResponse
    {
        $model = $this->server($request, $dispatcher, $server);
        $to = CarbonImmutable::now();
        $from = $to->subHours(max(1, min((int) $request->query('hours', 24), 720)));
        $samples = $dispatcher->query(ServerHistoryQuery::class, [(string) $model->brand_id], 'static', (string) $model->getKey(), $from, $to)->get();

        return response()->json(['data' => ServerHistoryData::ofSamples($samples, $from, $to)->toArray()]);
    }

    #[Endpoint(summary: 'Add a static server', errors: ['validation_failed'], request: StaticServerInput::class)]
    #[Returns(data: StaticServerRowData::class, status: 201)]
    public function store(Request $request, ActionDispatcher $dispatcher): JsonResponse
    {
        $brand = $this->brand($request);
        $input = StaticServerInput::validateAndCreate($request->all());

        /** @var StaticServer $saved */
        $saved = $dispatcher->dispatch(SaveStaticServer::class, (string) $brand->getKey(), $input);

        return $this->answer($brand, $dispatcher, (string) $saved->getKey(), 201);
    }

    #[Endpoint(summary: 'Replace a static server\'s details; a password left out keeps its value unless the address changes, a clear flag drops it', errors: ['validation_failed'], request: StaticServerInput::class)]
    #[Returns(data: StaticServerRowData::class)]
    public function update(Request $request, string $server, ActionDispatcher $dispatcher): JsonResponse
    {
        $brand = $this->brand($request);
        $model = $this->server($request, $dispatcher, $server);
        $input = StaticServerInput::validateAndCreate($request->all());

        $dispatcher->dispatch(SaveStaticServer::class, $model->brand_id, $input, $model);

        return $this->answer($brand, $dispatcher, (string) $model->getKey());
    }

    #[Endpoint(summary: 'Enable or disable a static server; a disabled one is no longer offered at the desk and a match already on it keeps it', errors: ['validation_failed'], request: StaticServerToggleData::class)]
    #[Returns(data: StaticServerRowData::class)]
    public function toggle(Request $request, string $server, ActionDispatcher $dispatcher): JsonResponse
    {
        $brand = $this->brand($request);
        $model = $this->server($request, $dispatcher, $server);
        $input = StaticServerToggleData::validateAndCreate($request->all());

        $dispatcher->dispatch(ToggleStaticServer::class, $model, $input->enabled);

        return $this->answer($brand, $dispatcher, (string) $model->getKey());
    }

    #[Endpoint(summary: 'Delete a static server; refused while a match holds it', errors: ['validation_failed'], noContent: true)]
    public function destroy(Request $request, string $server, ActionDispatcher $dispatcher): Response
    {
        $dispatcher->dispatch(DeleteStaticServer::class, $this->server($request, $dispatcher, $server));

        return response()->noContent();
    }

    /**
     * A server of the path's brand through the console's own finder; another
     * brand's is a 404.
     */
    private function server(Request $request, ActionDispatcher $dispatcher, string $server): StaticServer
    {
        $brandId = (string) $this->brand($request)->getKey();
        abort_unless(Str::isUlid($server), 404);

        /** @var StaticServer|null $model */
        $model = $dispatcher->query(StaticServersQuery::class, [$brandId])->whereKey($server)->first();

        abort_if($model === null, 404);

        return $model;
    }

    /** The row again through the Query, so the answer carries the game's name and who holds the server. */
    private function answer(Brand $brand, ActionDispatcher $dispatcher, string $id, int $status = 200): JsonResponse
    {
        /** @var StaticServer $row */
        $row = $dispatcher->query(StaticServersQuery::class, [(string) $brand->getKey()])->whereKey($id)->firstOrFail();

        return response()->json(['data' => StaticServerRowData::ofModel($row, [(string) $brand->getKey() => $brand->name], app(ServerStatusStore::class)->get('static:'.$row->getKey()))->toArray()], $status);
    }
}
