<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Konventix\Competition\Enums\CompetitionStatus;
use Konventix\Competition\Events\CompetitionCancelled;
use Konventix\Competition\Events\CompetitionDetailsChanged;
use Konventix\Competition\Events\CompetitionFinished;
use Konventix\Competition\Events\CompetitionPublished;
use Konventix\Competition\Events\CompetitionStarted;
use Konventix\Competition\Events\CompetitionUnpublished;
use Konventix\Competition\Models\Competition;
use Konventix\Sponsoring\Models\CompetitionSummary;

/**
 * Sponsoring's copy of every competition (competition sponsors and prizes
 * design §3): brand, event, name and status, projected from Competition's
 * contract events and never gated on the module, so a brand that switches
 * Sponsoring on later already has its competitions. A draft is known from
 * its creation (R1); `competition:announce-competitions` is the backfill.
 */
function sponsoringSummaryOf(string $competitionId): CompetitionSummary
{
    return CompetitionSummary::withoutBrandScope()->where('competition_id', $competitionId)->firstOrFail();
}

it('learns a draft from CompetitionCreated with the module off', function (): void {
    $brand = $this->withBrand();
    $eventId = sponsoringEvent($brand);

    $competitionId = sponsoringCompetition($brand, $eventId, 'Night Cup', status: 'draft');

    $summary = sponsoringSummaryOf($competitionId);

    expect($summary->brand_id)->toBe($brand->getKey())
        ->and($summary->event_id)->toBe($eventId)
        ->and($summary->name)->toBe('Night Cup')
        ->and($summary->status)->toBe('draft');
});

it('moves the summary with a draft\'s event change and renames it', function (): void {
    $brand = $this->withBrand();
    $eventId = sponsoringEvent($brand);
    $other = sponsoringEvent($brand, name: 'Wintercon');
    $competitionId = sponsoringCompetition($brand, $eventId, status: 'draft');

    event(new CompetitionDetailsChanged(
        competitionId: $competitionId,
        brandId: $brand->getKey(),
        eventId: $other,
        previousEventId: $eventId,
        name: 'Winter Cup',
        slug: 'winter-cup',
        status: 'draft',
        startsAt: null,
        at: now()->toIso8601String(),
    ));

    expect(sponsoringSummaryOf($competitionId)->event_id)->toBe($other)
        ->and(sponsoringSummaryOf($competitionId)->name)->toBe('Winter Cup')
        ->and(CompetitionSummary::withoutBrandScope()->where('competition_id', $competitionId)->count())->toBe(1);
});

it('follows the status through the lifecycle events', function (): void {
    $brand = $this->withBrand();
    $eventId = sponsoringEvent($brand);
    $competitionId = sponsoringCompetition($brand, $eventId, status: 'draft');
    $brandId = (string) $brand->getKey();
    $disciplineId = (string) Str::ulid();
    $at = now()->toIso8601String();
    $status = fn (): string => sponsoringSummaryOf($competitionId)->status;

    event(new CompetitionPublished($competitionId, $eventId, $disciplineId, $brandId, 'Main Cup', 'main-cup', 'published', null, $at));
    expect($status())->toBe('published');

    event(new CompetitionUnpublished($competitionId, $eventId, $brandId, $at));
    expect($status())->toBe('draft');

    event(new CompetitionStarted($competitionId, $eventId, $disciplineId, $brandId, 'running', $at));
    expect($status())->toBe('running');

    event(new CompetitionFinished($competitionId, $eventId, $disciplineId, $brandId, 'finished', $at));
    expect($status())->toBe('finished');

    event(new CompetitionCancelled($competitionId, $eventId, $disciplineId, $brandId, 'cancelled', $at));
    expect($status())->toBe('cancelled')
        ->and(sponsoringSummaryOf($competitionId)->isCancelled())->toBeTrue();
});

it('creates no row from a status-only event about a competition it never heard of', function (): void {
    $brand = $this->withBrand();
    $unknown = (string) Str::ulid();

    event(new CompetitionCancelled($unknown, (string) Str::ulid(), (string) Str::ulid(), $brand->getKey(), 'cancelled', now()->toIso8601String()));
    event(new CompetitionUnpublished($unknown, (string) Str::ulid(), $brand->getKey(), now()->toIso8601String()));

    expect(CompetitionSummary::withoutBrandScope()->where('competition_id', $unknown)->exists())->toBeFalse();
});

it('is backfilled by competition:announce-competitions, drafts included', function (): void {
    $brand = $this->withBrand();
    $eventId = (string) Str::ulid();
    $draft = Competition::factory()->forEvent($eventId)->unpublished()->create(['name' => 'Draft Cup', 'slug' => 'draft-cup']);
    $published = Competition::factory()->forEvent($eventId)->status(CompetitionStatus::Published)->create(['name' => 'Main Cup', 'slug' => 'main-cup']);

    $this->artisan('competition:announce-competitions')->assertSuccessful();

    expect(sponsoringSummaryOf($draft->id)->status)->toBe('draft')
        ->and(sponsoringSummaryOf($published->id)->status)->toBe('published')
        ->and(sponsoringSummaryOf($published->id)->event_id)->toBe($eventId)
        ->and(sponsoringSummaryOf($published->id)->brand_id)->toBe($brand->getKey());

    // A second run changes nothing.
    $this->artisan('competition:announce-competitions')->assertSuccessful();

    expect(CompetitionSummary::withoutBrandScope()->whereIn('competition_id', [$draft->id, $published->id])->count())->toBe(2);
});
