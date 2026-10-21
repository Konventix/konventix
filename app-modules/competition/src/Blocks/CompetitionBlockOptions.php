<?php

declare(strict_types=1);

namespace Konventix\Competition\Blocks;

use Illuminate\Support\Collection;
use Konventix\Competition\Data\Blocks\CompetitionBlockCompetitionOptionData;
use Konventix\Competition\Data\Blocks\CompetitionBlockEventOptionData;
use Konventix\Competition\Data\Blocks\CompetitionBlockOptionsData;
use Konventix\Competition\Models\Competition;
use Konventix\Competition\Models\EventSummary;
use Konventix\Competition\Queries\BrandCompetitionsQuery;
use Konventix\Competition\Queries\PageEditorCompetitionsQuery;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Exceptions\AuthorizationDenied;
use Konventix\Platform\Blocks\BlockEditorTarget;
use Konventix\Platform\Enums\BlockEditorSurface;

/**
 * The editor options the four Competition blocks share, for the editor-context
 * hook (`Platform\Blocks\ProvidesEditorContext`, D-PLT-15): the page brand's
 * events that have competitions, and its competitions — drafts included, so
 * the editor can say that a draft renders nothing.
 *
 * Asked while the page editor is being opened: the competitions come through
 * {@see BrandCompetitionsQuery} for somebody who sees competitions and
 * {@see PageEditorCompetitionsQuery} (Platform's `manage-static-pages`,
 * Competition's rows) for somebody who composes pages — the order
 * `CompetitionChoicesController` asks them in — and a person who holds
 * neither (the editor also opens for `view-static-pages`) simply gets no
 * options, not a reported error. The events come from this module's own
 * `EventSummary` under the composition's brand, which the hook puts in
 * context. Nothing is fetched by the editor afterwards.
 */
final class CompetitionBlockOptions
{
    public function __construct(private readonly ActionDispatcher $dispatcher) {}

    public function for(BlockEditorTarget $target): ?CompetitionBlockOptionsData
    {
        // Competition blocks are page blocks; a footer column or an
        // operator-wide composition has no brand to read competitions of.
        if ($target->surface !== BlockEditorSurface::Page || $target->brandId === null) {
            return null;
        }

        try {
            $rows = $this->dispatcher->query(BrandCompetitionsQuery::class, [$target->brandId]);
        } catch (AuthorizationDenied) {
            try {
                $rows = $this->dispatcher->query(PageEditorCompetitionsQuery::class, [$target->brandId]);
            } catch (AuthorizationDenied) {
                return null;
            }
        }

        /** @var \Illuminate\Database\Eloquent\Collection<int, Competition> $competitions */
        $competitions = $rows->orderBy('name')->get(['id', 'name', 'event_id', 'status']);

        /** @var Collection<string, EventSummary> $events */
        $events = EventSummary::query()
            ->whereIn('event_id', $competitions->pluck('event_id')->unique()->values()->all())
            ->whereNotNull('name')
            ->orderBy('name')
            ->get()
            ->keyBy('event_id');

        $counts = $competitions->countBy('event_id');

        return new CompetitionBlockOptionsData(
            events: array_values($events->map(static fn (EventSummary $event): CompetitionBlockEventOptionData => new CompetitionBlockEventOptionData(
                id: $event->event_id,
                name: (string) $event->name,
                listed: $event->isListedPublicly(),
                competitions: (int) ($counts[$event->event_id] ?? 0),
            ))->all()),
            competitions: array_values($competitions->map(static fn (Competition $competition): CompetitionBlockCompetitionOptionData => new CompetitionBlockCompetitionOptionData(
                id: $competition->id,
                name: $competition->name,
                eventId: $competition->event_id,
                eventName: $events->get($competition->event_id)?->name,
                status: $competition->status,
                listed: $events->get($competition->event_id)?->isListedPublicly() ?? false,
            ))->all()),
        );
    }
}
