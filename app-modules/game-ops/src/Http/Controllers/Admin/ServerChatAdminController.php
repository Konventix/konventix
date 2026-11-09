<?php

declare(strict_types=1);

namespace Konventix\GameOps\Http\Controllers\Admin;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Konventix\GameOps\Actions\HideServerChatLine;
use Konventix\GameOps\Actions\ReplyInServerChat;
use Konventix\GameOps\Actions\RotateServerChatToken;
use Konventix\GameOps\Data\ServerChatLineData;
use Konventix\GameOps\Data\ServerChatServerData;
use Konventix\GameOps\Http\Controllers\Admin\Concerns\ScopesToOperator;
use Konventix\GameOps\Models\ServerChatLine;
use Konventix\GameOps\Models\StaticServer;
use Konventix\GameOps\Queries\ServerChatLinesQuery;
use Konventix\GameOps\Queries\StaticServersQuery;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Operators\ConsoleScope;
use Konventix\Platform\Operators\ConsoleSelectionClass;
use Konventix\Platform\Operators\SelectionClass;

/**
 * Operator console: one catalogue server's chat (#760, D-GOP-21, D-GOP-27),
 * Minecraft or CS2, one page for both: the recent lines, the desk's reply box
 * and, per kind, the plugin's token (generate or rotate, shown once) and its
 * webhook URL, or a CS2 fun server's log address state and its secret's
 * rotation. Dispatcher-only (D-GOP-15): reads
 * through `StaticServersQuery` and `ServerChatLinesQuery`, writes through
 * the Actions; behind `manage-servers`. Rotating on a CS2 server that is
 * no fun server is a validation error. A Minecraft token is flashed to the
 * redirect that follows the rotation and nowhere else: no prop, no log, no API.
 */
#[ConsoleSelectionClass(SelectionClass::BrandBound)]
final class ServerChatAdminController
{
    use ScopesToOperator;

    /** The newest lines the view holds; older ones are in the database until pruned. */
    private const int RECENT = 200;

    public function show(string $server, ActionDispatcher $dispatcher, ConsoleScope $scope): Response
    {
        $model = $this->findServer($dispatcher, $server);

        return Inertia::render('admin/game-ops/servers/Chat', [
            'server' => ServerChatServerData::ofModel($model, $scope->brandNames()[$model->brand_id] ?? '—'),
            'lines' => $this->recent($dispatcher, $model),
        ]);
    }

    public function rotate(string $server, ActionDispatcher $dispatcher): RedirectResponse
    {
        $model = $this->findServer($dispatcher, $server);

        $token = $dispatcher->dispatch(RotateServerChatToken::class, $model);

        // A CS2 fun server's secret is shown to nobody: only Minecraft has a token to copy.
        if (is_string($token)) {
            Inertia::flash('chatToken', $token);
        }

        return back();
    }

    public function reply(Request $request, string $server, ActionDispatcher $dispatcher): RedirectResponse
    {
        $model = $this->findServer($dispatcher, $server);
        $text = $request->validate(['text' => ['required', 'string', 'max:256']])['text'];

        $dispatcher->dispatch(ReplyInServerChat::class, $model, $text);

        return back();
    }

    public function hide(string $server, string $line, ActionDispatcher $dispatcher): RedirectResponse
    {
        $model = $this->findServer($dispatcher, $server);

        /** @var ServerChatLine|null $row */
        $row = $dispatcher->query(ServerChatLinesQuery::class, app(ConsoleScope::class)->brandIds(), (string) $model->getKey(), $line)->first();

        abort_if($row === null, 404);

        $dispatcher->dispatch(HideServerChatLine::class, $row);

        return back();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function recent(ActionDispatcher $dispatcher, StaticServer $server): array
    {
        $rows = $dispatcher->query(ServerChatLinesQuery::class, app(ConsoleScope::class)->brandIds(), (string) $server->getKey())
            ->limit(self::RECENT)
            ->get();

        // Newest last, the way a chat reads.
        return array_values(array_map(
            static fn (ServerChatLine $line): array => ServerChatLineData::ofModel($line)->toArray(),
            array_reverse($rows->all()),
        ));
    }

    /**
     * Through the Query, over every brand this user may see: a server
     * outside the scope is a 404; one of a
     * visible brand with GameOps off is the "module not enabled" page.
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
