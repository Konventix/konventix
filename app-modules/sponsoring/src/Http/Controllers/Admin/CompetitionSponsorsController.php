<?php

declare(strict_types=1);

namespace Konventix\Sponsoring\Http\Controllers\Admin;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Media\MediaLibrary;
use Konventix\Platform\Operators\ConsoleScope;
use Konventix\Platform\Operators\ConsoleSelectionClass;
use Konventix\Platform\Operators\SelectionClass;
use Konventix\Sponsoring\Actions\SyncCompetitionSponsors;
use Konventix\Sponsoring\Data\CompetitionSponsorsPageData;
use Konventix\Sponsoring\Data\EventSponsorSelectionInput;
use Konventix\Sponsoring\Http\Controllers\Admin\Concerns\ScopesToOperator;
use Konventix\Sponsoring\Models\EventSummary;
use Konventix\Sponsoring\Queries\BrandSponsorsQuery;
use Konventix\Sponsoring\Queries\CompetitionSponsorSelectionQuery;
use Konventix\Sponsoring\Queries\EventSummariesQuery;

/**
 * Competition › Sponsors (competition sponsors and prizes design §4): pick
 * the competition's sponsors from its brand and order them; one save for
 * both. Reached from the competition editor through the
 * `competition.admin.edit` slot (Competition names no Sponsoring route —
 * ADR-0004). Dispatcher-only (ADR-0015): the competition comes from
 * `CompetitionSummariesQuery` (capability first, then scope), the lists from
 * their Queries, the save is `SyncCompetitionSponsors`. The save body has
 * Event › Sponsors' shape, so it reuses `EventSponsorSelectionInput`.
 */
#[ConsoleSelectionClass(SelectionClass::EventAddressed)]
final class CompetitionSponsorsController
{
    use ScopesToOperator;

    public function edit(string $competition, ActionDispatcher $dispatcher, MediaLibrary $library): Response
    {
        $summary = $this->findCompetitionSummary($dispatcher, $competition);

        /** @var list<string> $selectedIds */
        $selectedIds = $dispatcher->query(CompetitionSponsorSelectionQuery::class, $summary)
            ->pluck('sponsor_id')
            ->map(strval(...))
            ->all();

        /** @var EventSummary|null $event */
        $event = $dispatcher->query(EventSummariesQuery::class, [$summary->brand_id])
            ->where('event_id', $summary->event_id)
            ->first();

        $sponsors = $dispatcher->query(BrandSponsorsQuery::class, $summary->brand_id)->get();

        return Inertia::render('admin/sponsors/CompetitionSponsors', [
            'page' => CompetitionSponsorsPageData::of(
                $summary,
                $event,
                app(ConsoleScope::class)->brandNames()[$summary->brand_id] ?? '—',
                $selectedIds,
                $sponsors,
                now(),
                $library,
            )->toArray(),
        ]);
    }

    public function update(Request $request, string $competition, ActionDispatcher $dispatcher): RedirectResponse
    {
        $summary = $this->findCompetitionSummary($dispatcher, $competition);

        $dispatcher->dispatch(SyncCompetitionSponsors::class, $summary, EventSponsorSelectionInput::validateAndCreate($request->all())->sponsorIds);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Sponsors saved.')]);

        return to_route('admin.competitions.sponsors.edit', $summary->competition_id);
    }
}
