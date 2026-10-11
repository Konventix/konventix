<?php

declare(strict_types=1);

namespace Konventix\Competition\Hub;

use Illuminate\Contracts\Auth\Authenticatable;
use Konventix\Competition\Data\PrizesCardCompetitionData;
use Konventix\Competition\Data\PrizesCardData;
use Konventix\Competition\Enums\CompetitionStatus;
use Konventix\Competition\Models\Competition;
use Konventix\Competition\Models\EventSummary;
use Konventix\Competition\Prizes\PrizeShowcase;
use Konventix\Platform\Data\ActiveEventData;

/**
 * The payload behind the hub's `competition.prizes` card (competition
 * sponsors and prizes design §5, D-CSP-09): the running event's published
 * competitions that list prizes, in the tournament index's order, each with
 * its prizes as `PrizeShowcase` shows them. Cancelled competitions are left
 * out — nothing to win there (ruling R4). Null withdraws the card.
 *
 * Runs on the brand host, so `BrandScope` keeps it to the ambient brand.
 */
final class PrizesCard
{
    public function __construct(private readonly PrizeShowcase $showcase) {}

    public function __invoke(ActiveEventData $event, Authenticatable $user): ?PrizesCardData
    {
        // Cancelled competitions are left out on purpose: nothing to win there (ruling R4).
        /** @var list<Competition> $competitions */
        $competitions = Competition::query()
            ->where('event_id', $event->eventId)
            ->whereNotIn('status', [CompetitionStatus::Draft->value, CompetitionStatus::Cancelled->value])
            ->orderByRaw('starts_at IS NULL')
            ->orderBy('starts_at')
            ->orderBy('name')
            ->orderBy('id')
            ->get()
            ->values()
            ->all();

        $prizes = $this->showcase->prizesFor($competitions, now());
        $slug = $this->eventSlug($event);
        $rows = [];

        foreach ($competitions as $competition) {
            if (($prizes[$competition->id] ?? []) === []) {
                continue;
            }

            $rows[] = new PrizesCardCompetitionData(
                name: $competition->name,
                url: $slug === null
                    ? ''
                    : route('competition.page', ['slug' => $slug, 'competition' => $competition->slug], absolute: false),
                prizes: $prizes[$competition->id],
            );
        }

        return $rows === [] ? null : new PrizesCardData($rows);
    }

    /** `NextGamesCard::eventSlug()`'s rule. */
    private function eventSlug(ActiveEventData $event): ?string
    {
        $slug = EventSummary::query()->where('event_id', $event->eventId)->value('slug') ?? $event->eventSlug;

        return is_string($slug) && $slug !== '' ? $slug : null;
    }
}
