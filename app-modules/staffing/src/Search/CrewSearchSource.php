<?php

declare(strict_types=1);

namespace Konventix\Staffing\Search;

use Illuminate\Database\Eloquent\Builder;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Search\LikeTerm;
use Konventix\Platform\Search\SearchRequest;
use Konventix\Platform\Search\SearchResult;
use Konventix\Platform\Search\SearchSource;
use Konventix\Staffing\Models\CrewMember;
use Konventix\Staffing\Models\CrewTeamMembership;
use Konventix\Staffing\Models\StafferProfile;
use Konventix\Staffing\Queries\CrewMembersQuery;
use Konventix\Staffing\Queries\EventSummaryQuery;
use Konventix\Staffing\Queries\TeamsQuery;

/**
 * Crew members in the console search (#677, D-SRC-06/09): display name and
 * username, read through the `CrewMembersQuery` behind the crew matrix
 * (`staffing.view-roster`, the brands in reach). The matrix filters in the
 * browser and shows a name, a username and the person's teams with their
 * function, never an e-mail address, so the address is not searched here
 * either. A hit shows those same things, the event too; it is `personal`, so a
 * search that returns one is audited without its term (D-SRC-07). The function
 * is shown because the console crew list shows it, and is kept out of anything
 * public. It opens that event's crew list. With an event picked (D-SRC-08)
 * only that event's crew is found.
 */
final class CrewSearchSource implements SearchSource
{
    public function module(): string
    {
        return 'staffing';
    }

    public function type(): string
    {
        return 'staffing-crew';
    }

    public function query(): string
    {
        return CrewMembersQuery::class;
    }

    public function results(Actor $actor, SearchRequest $request): array
    {
        $dispatcher = app(ActionDispatcher::class)->as($actor);
        $table = (new CrewMember)->getTable();
        $profiles = (new StafferProfile)->getTable();

        // The matrix names a person by display name and username (`@` optional).
        $username = ltrim($request->term, '@');
        $people = StafferProfile::query()
            ->select("{$profiles}.id")
            ->where(function (Builder $inner) use ($request, $username, $profiles): void {
                $inner->where(fn (Builder $named) => LikeTerm::contains($named, $request->term, ["{$profiles}.display_name"]))
                    ->when($username !== '', fn (Builder $query) => $query->orWhere("{$profiles}.username", 'ilike', '%'.LikeTerm::escape($username).'%'));
            });

        $rows = $dispatcher->query(CrewMembersQuery::class, $request->brandIds)
            ->whereIn("{$table}.user_id", $people)
            ->when($request->eventId !== null, fn ($query) => $query->where("{$table}.event_id", $request->eventId))
            ->orderBy(StafferProfile::query()->select('display_name')->whereColumn("{$profiles}.id", "{$table}.user_id"))
            ->orderBy("{$table}.id")
            ->limit($request->limit)
            ->get();

        if ($rows->isEmpty()) {
            return [];
        }

        // Four reads for the page, not four per row.
        $names = StafferProfile::query()
            ->whereIn('id', $rows->pluck('user_id')->unique()->values()->all())
            ->get(['id', 'display_name', 'username'])
            ->keyBy('id');
        $events = $dispatcher->query(EventSummaryQuery::class, $request->brandIds)
            ->whereIn('event_id', $rows->pluck('event_id')->unique()->values()->all())
            ->pluck('name', 'event_id');
        $cells = CrewTeamMembership::withoutBrandScope()
            ->whereIn('brand_id', $request->brandIds)
            ->whereIn('crew_member_id', $rows->pluck('id')->all())
            ->orderBy('created_at')->orderBy('id')
            ->get(['crew_member_id', 'team_id', 'function'])
            ->groupBy('crew_member_id');
        $teams = $cells->isEmpty() ? collect() : $dispatcher->query(TeamsQuery::class, $request->brandIds)
            ->whereIn('id', $cells->flatten(1)->pluck('team_id')->unique()->values()->all())
            ->pluck('name', 'id');

        $label = __('Crew members');

        $results = [];

        foreach ($rows as $member) {
            $profile = $names->get($member->user_id);
            $function = [];

            foreach ($cells->get($member->id, collect()) as $cell) {
                $team = $teams[$cell->team_id] ?? null;

                if ($team !== null) {
                    $function[] = $cell->function === null || $cell->function === '' ? $team : "{$team} ({$cell->function})";
                }
            }

            $results[] = new SearchResult(
                id: (string) $member->getKey(),
                type: $this->type(),
                typeLabel: $label,
                title: $profile->display_name ?? '',
                url: route('admin.events.staffing.crew.index', $member->event_id, absolute: false),
                subtitle: implode(' · ', array_filter([
                    $profile?->username === null ? null : '@'.$profile->username,
                    $events[$member->event_id] ?? null,
                    implode(', ', $function),
                ], static fn (?string $part): bool => $part !== null && $part !== '')),
                personal: true,
                exact: $member->getKey() === strtolower($request->term) || ($profile?->username !== null && strcasecmp($profile->username, $username) === 0),
            );
        }

        return $results;
    }
}
