<?php

declare(strict_types=1);

namespace Konventix\Content\Search;

use Konventix\Content\Enums\ContentType;
use Konventix\Content\Enums\PublicationState;
use Konventix\Content\Models\ContentEntry;
use Konventix\Content\Queries\EditableEntriesQuery;
use Konventix\Content\Queries\EntriesQuery;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Operators\ConsoleScope;
use Konventix\Platform\Search\LikeTerm;
use Konventix\Platform\Search\SearchRequest;
use Konventix\Platform\Search\SearchResult;
use Konventix\Platform\Search\SearchSource;
use Konventix\Platform\Search\Snippet;

/**
 * Content entries in the console search (#677, D-SRC-09): title and slug, as
 * the editorial list searches them, read through its `EntriesQuery`
 * (`content.view-entries`). The body and teaser are long text and wait for the
 * full-text slice. A hit shows the title, the slug, the entry type, the brand
 * when the person reaches several, and the publication state. The list's author
 * name stays out (a result row has no use for a person's name there). It opens
 * the editor when the person may manage entries (`EditableEntriesQuery`), and
 * otherwise the list filtered to the entry, since the editor is behind a
 * capability the search must not promise. An entry may belong to an event, but
 * the list has no event filter and brand-wide entries have none, so an event
 * pick leaves entries unchanged.
 */
final class ContentEntrySearchSource implements SearchSource
{
    public function module(): string
    {
        return 'content';
    }

    public function type(): string
    {
        return 'content-entry';
    }

    public function query(): string
    {
        return EntriesQuery::class;
    }

    public function results(Actor $actor, SearchRequest $request): array
    {
        $dispatcher = app(ActionDispatcher::class)->as($actor);
        $table = (new ContentEntry)->getTable();

        $rows = LikeTerm::containsOrKey(
            $dispatcher->query(EntriesQuery::class, $request->brandIds),
            $request->term,
            ["{$table}.title", "{$table}.slug"],
            fullText: ["{$table}.title", "{$table}.teaser", "{$table}.body"],
        )
            ->orderByDesc("{$table}.updated_at")
            ->orderBy("{$table}.id")
            ->limit($request->limit)
            ->get();

        $canEdit = $dispatcher->canQuery(EditableEntriesQuery::class);
        $brands = app(ConsoleScope::class)->brandNames();
        $label = __('Content');

        $results = [];

        foreach ($rows as $entry) {
            $brand = count($brands) > 1 ? ($brands[$entry->brand_id] ?? null) : null;

            $results[] = new SearchResult(
                id: (string) $entry->getKey(),
                type: $this->type(),
                typeLabel: $label,
                title: $entry->title,
                url: $canEdit
                    ? route('admin.content.edit', $entry->getKey(), absolute: false)
                    : route('admin.content.index', ['search' => $entry->title], absolute: false),
                subtitle: implode(' · ', array_filter([$entry->slug, $this->typeLabel($entry->type), $brand])),
                badge: $this->stateLabel($entry->state),
                badgeState: match ($entry->state) {
                    PublicationState::Published => SearchResult::STATE_OK,
                    default => null,
                },
                snippet: Snippet::around($entry->body, $request->term) ?? Snippet::around($entry->teaser, $request->term),
                exact: $entry->getKey() === strtolower($request->term) || strcasecmp($entry->slug, $request->term) === 0,
            );
        }

        return $results;
    }

    private function typeLabel(ContentType $type): string
    {
        return match ($type) {
            ContentType::News => __('News'),
            ContentType::Page => __('Static page'),
            ContentType::Announcement => __('Announcement'),
        };
    }

    private function stateLabel(PublicationState $state): string
    {
        return match ($state) {
            PublicationState::Draft => __('Draft'),
            PublicationState::Scheduled => __('Scheduled for publication'),
            PublicationState::Published => __('Published'),
            PublicationState::Unpublished => __('Unpublished'),
            PublicationState::Archived => __('Archived'),
        };
    }
}
