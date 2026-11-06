<?php

declare(strict_types=1);

namespace Konventix\Competition\Search;

use Konventix\Competition\Enums\CompetitionStatus;
use Konventix\Competition\Models\Competition;
use Konventix\Competition\Models\Discipline;
use Konventix\Competition\Queries\CompetitionsAdminQuery;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Operators\ConsoleEventSources;
use Konventix\Platform\Search\LikeTerm;
use Konventix\Platform\Search\SearchRequest;
use Konventix\Platform\Search\SearchResult;
use Konventix\Platform\Search\SearchSource;
use Konventix\Platform\Search\Snippet;

/**
 * Competitions in the console search (#677, D-SRC-06/09): name, read through
 * the same `CompetitionsAdminQuery` as the competition list
 * (`competition.view-competitions`). A hit shows what the list shows without
 * its dates and counts: the name, the event and discipline it belongs to, and
 * the lifecycle state. The edit page opens on that same Query (its writes are
 * the Actions' own capability), so every hit links there. With an event picked
 * (D-SRC-08) only that event's competitions are found.
 */
final class CompetitionSearchSource implements SearchSource
{
    public function module(): string
    {
        return 'competition';
    }

    public function type(): string
    {
        return 'competition';
    }

    public function query(): string
    {
        return CompetitionsAdminQuery::class;
    }

    public function results(Actor $actor, SearchRequest $request): array
    {
        $table = (new Competition)->getTable();

        $rows = LikeTerm::containsOrKey(
            app(ActionDispatcher::class)->as($actor)->query(CompetitionsAdminQuery::class, $request->brandIds),
            $request->term,
            ["{$table}.name", "{$table}.slug"],
            fullText: ["{$table}.description", "{$table}.rules"],
        )
            ->when($request->eventId !== null, fn ($query) => $query->where("{$table}.event_id", $request->eventId))
            ->orderByDesc("{$table}.starts_at")
            ->orderBy("{$table}.name")
            ->limit($request->limit)
            ->get();

        if ($rows->isEmpty()) {
            return [];
        }

        // One read for the page, not one per row (the list does the same).
        $disciplines = Discipline::withoutBrandScope()
            ->whereIn('id', $rows->pluck('discipline_id')->unique()->values()->all())
            ->pluck('name', 'id');
        $events = array_column(app(ConsoleEventSources::class)->eventsFor(null), 'name', 'id');
        $label = __('Competitions');

        $results = [];

        foreach ($rows as $competition) {
            $results[] = new SearchResult(
                id: (string) $competition->getKey(),
                type: $this->type(),
                typeLabel: $label,
                title: $competition->name,
                url: route('admin.competitions.edit', $competition->getKey(), absolute: false),
                subtitle: implode(' · ', array_filter([
                    $events[$competition->event_id] ?? null,
                    $disciplines[$competition->discipline_id] ?? null,
                ])),
                badge: $competition->status->label(),
                badgeState: match ($competition->status) {
                    CompetitionStatus::Published, CompetitionStatus::SignupClosed, CompetitionStatus::Running => SearchResult::STATE_OK,
                    CompetitionStatus::Cancelled => SearchResult::STATE_DANGER,
                    default => null,
                },
                snippet: Snippet::around($competition->description, $request->term) ?? Snippet::around($competition->rules, $request->term),
                exact: $competition->getKey() === strtolower($request->term) || strcasecmp($competition->slug, $request->term) === 0,
            );
        }

        return $results;
    }
}
