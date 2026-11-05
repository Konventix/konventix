<?php

declare(strict_types=1);

namespace Konventix\GameOps\Search;

use Konventix\GameOps\Models\StaticServer;
use Konventix\GameOps\Queries\StaticServersQuery;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Operators\ConsoleScope;
use Konventix\Platform\Search\LikeTerm;
use Konventix\Platform\Search\SearchRequest;
use Konventix\Platform\Search\SearchResult;
use Konventix\Platform\Search\SearchSource;

/**
 * Catalogue servers in the console search (#677): name and host, as the
 * servers list searches them, read through the same `StaticServersQuery`
 * (`game-ops.manage-servers`). A hit shows the list's endpoint (host and port),
 * game and whether the server is enabled; never a password, a note or the team
 * that holds the server. Servers have no page of their own (the list edits them
 * in a dialog), so a hit opens the list with the name searched, narrowed to the
 * server's brand. A server belongs to a brand, not an event.
 */
final class ServerSearchSource implements SearchSource
{
    public function module(): string
    {
        return 'game-ops';
    }

    public function type(): string
    {
        return 'game-server';
    }

    public function query(): string
    {
        return StaticServersQuery::class;
    }

    public function results(Actor $actor, SearchRequest $request): array
    {
        $table = (new StaticServer)->getTable();

        $rows = LikeTerm::containsOrKey(
            app(ActionDispatcher::class)->as($actor)->query(StaticServersQuery::class, $request->brandIds),
            $request->term,
            ["{$table}.name", "{$table}.host"],
        )
            ->orderBy("{$table}.name")
            ->orderBy("{$table}.id")
            ->limit($request->limit)
            ->get();

        $brands = app(ConsoleScope::class)->brandNames();
        $label = __('Game servers');
        $disabled = (string) __('Disabled');

        $results = [];

        foreach ($rows as $server) {
            $game = $server->getAttributes()['game_name'] ?? null;
            $brand = count($brands) > 1 ? ($brands[$server->brand_id] ?? null) : null;

            $results[] = new SearchResult(
                id: (string) $server->getKey(),
                type: $this->type(),
                typeLabel: $label,
                title: $server->name,
                url: route('admin.game-ops.servers.index', ['search' => $server->name, 'brand' => $server->brand_id], absolute: false),
                subtitle: implode(' · ', array_filter(["{$server->host}:{$server->port}", is_string($game) ? $game : null, $brand])),
                badge: $server->is_enabled ? null : $disabled,
                exact: $server->getKey() === strtolower($request->term),
            );
        }

        return $results;
    }
}
