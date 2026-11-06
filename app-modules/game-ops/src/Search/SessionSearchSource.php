<?php

declare(strict_types=1);

namespace Konventix\GameOps\Search;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;
use Konventix\GameOps\Data\SessionRowData;
use Konventix\GameOps\Enums\MatchSessionState;
use Konventix\GameOps\Queries\SessionsQuery;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Operators\ConsoleScope;
use Konventix\Platform\Search\LikeTerm;
use Konventix\Platform\Search\SearchRequest;
use Konventix\Platform\Search\SearchResult;
use Konventix\Platform\Search\SearchSource;

/**
 * Game sessions in the console search (#677): team names, read through the same
 * `SessionsQuery` as the desk's session list (`game-ops.view-sessions`). A hit
 * shows the list's title ("Team A vs Team B"), game and mode, brand, and the
 * session's state; no member, no server password, no date.
 *
 * **Team names, not text.** The list matches `sides::text`, which also matches
 * the snapshot's JSON keys (`name`, `entrant_id`, `member_user_ids`) and the
 * member ids: a search for "members" or "name" would hit every session. Here
 * the term is matched against the `name` of each side only
 * (`jsonb_array_elements(sides) -> name`), so a team is found by its name and by
 * nothing else. The session's own id, typed or pasted, matches too. A session
 * belongs to an event, so a picked event narrows the hits.
 */
final class SessionSearchSource implements SearchSource
{
    public function module(): string
    {
        return 'game-ops';
    }

    public function type(): string
    {
        return 'game-session';
    }

    public function query(): string
    {
        return SessionsQuery::class;
    }

    public function results(Actor $actor, SearchRequest $request): array
    {
        $table = 'game_ops_match_sessions';
        $pattern = '%'.LikeTerm::escape($request->term).'%';

        $rows = app(ActionDispatcher::class)->as($actor)
            ->query(SessionsQuery::class, $request->brandIds, ['event' => $request->eventId])
            ->where(function (Builder $match) use ($table, $pattern, $request): void {
                // A side that is not an object, or sides that are not a list, never raise.
                $match->whereRaw(
                    "exists (select 1 from jsonb_array_elements(case when jsonb_typeof({$table}.sides::jsonb) = 'array' then {$table}.sides::jsonb else '[]'::jsonb end) as side where side ->> 'name' ilike ?)",
                    [$pattern],
                );

                if (Str::isUlid($request->term)) {
                    $match->orWhere("{$table}.id", Str::lower($request->term));
                }
            })
            ->orderByDesc("{$table}.scheduled_at")
            ->orderBy("{$table}.id")
            ->limit($request->limit)
            ->get();

        $brands = app(ConsoleScope::class)->brandNames();
        $label = __('Game sessions');

        $results = [];

        foreach ($rows as $session) {
            $brand = count($brands) > 1 ? ($brands[$session->brand_id] ?? null) : null;

            $results[] = new SearchResult(
                id: (string) $session->getKey(),
                type: $this->type(),
                typeLabel: $label,
                title: SessionRowData::labelOf($session),
                url: route('admin.game-ops.sessions.show', $session->getKey(), absolute: false),
                subtitle: implode(' · ', array_filter([SessionRowData::gameLabelOf($session), $brand])),
                badge: $this->stateLabel($session->state),
                badgeState: match ($session->state) {
                    MatchSessionState::Live => SearchResult::STATE_OK,
                    MatchSessionState::Failed => SearchResult::STATE_DANGER,
                    default => null,
                },
                exact: $session->getKey() === strtolower($request->term),
            );
        }

        return $results;
    }

    private function stateLabel(MatchSessionState $state): string
    {
        return match ($state) {
            MatchSessionState::Waiting => __('Waiting'),
            MatchSessionState::Provisioning => __('Getting a server'),
            MatchSessionState::Configuring => __('Setting up'),
            MatchSessionState::Live => __('Live'),
            MatchSessionState::Ended => __('Ended'),
            MatchSessionState::Cancelled => __('Cancelled'),
            MatchSessionState::Failed => __('Needs the desk'),
        };
    }
}
