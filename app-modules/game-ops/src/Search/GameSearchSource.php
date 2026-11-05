<?php

declare(strict_types=1);

namespace Konventix\GameOps\Search;

use Konventix\GameOps\Models\Game;
use Konventix\GameOps\Queries\GamesQuery;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Operators\ConsoleScope;
use Konventix\Platform\Search\LikeTerm;
use Konventix\Platform\Search\SearchRequest;
use Konventix\Platform\Search\SearchResult;
use Konventix\Platform\Search\SearchSource;

/**
 * Games in the console search (#677): name and slug, as the games list
 * searches them, read through the same `GamesQuery`
 * (`game-ops.manage-catalogue`), which opens the list and the edit page alike.
 * A hit shows the list's slug, engine and mode count. A game belongs to a
 * brand, not an event, so an event pick leaves it unchanged.
 */
final class GameSearchSource implements SearchSource
{
    public function module(): string
    {
        return 'game-ops';
    }

    public function type(): string
    {
        return 'game';
    }

    public function query(): string
    {
        return GamesQuery::class;
    }

    public function results(Actor $actor, SearchRequest $request): array
    {
        $table = (new Game)->getTable();

        $rows = LikeTerm::containsOrKey(
            app(ActionDispatcher::class)->as($actor)->query(GamesQuery::class, $request->brandIds),
            $request->term,
            ["{$table}.name", "{$table}.slug"],
        )
            ->orderBy("{$table}.name")
            ->orderBy("{$table}.id")
            ->limit($request->limit)
            ->get();

        $brands = app(ConsoleScope::class)->brandNames();
        $label = __('Games');
        $retired = (string) __('Retired');

        $results = [];

        foreach ($rows as $game) {
            $modes = (int) ($game->getAttributes()['modes_count'] ?? 0);
            $brand = count($brands) > 1 ? ($brands[$game->brand_id] ?? null) : null;

            $results[] = new SearchResult(
                id: (string) $game->getKey(),
                type: $this->type(),
                typeLabel: $label,
                title: $game->name,
                url: route('admin.game-ops.games.edit', $game->getKey(), absolute: false),
                subtitle: implode(' · ', array_filter([$game->slug, $game->engine->value, trans_choice(':count mode|:count modes', $modes), $brand])),
                badge: $game->is_active ? null : $retired,
                exact: $game->getKey() === strtolower($request->term) || strcasecmp($game->slug, $request->term) === 0,
            );
        }

        return $results;
    }
}
