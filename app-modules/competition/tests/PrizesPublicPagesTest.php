<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Konventix\Competition\Actions\SaveCompetitionPrizes;
use Konventix\Competition\Enums\CompetitionStatus;
use Konventix\Competition\Models\Competition;
use Konventix\Platform\Caching\RequestMemo;
use Konventix\Platform\Data\SponsorChoiceData;
use Konventix\Platform\Data\SponsorDisplayData;
use Konventix\Platform\Media\MediaAccess;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\MediaItem;
use Konventix\Platform\Sponsors\SponsorDisplay;

/**
 * Prizes and sponsors on the public tournament pages (competition sponsors
 * and prizes design §5, D-CSP-05): prize cards in order with the sponsor
 * only while Sponsoring shows it, the competition's sponsor row, and on the
 * overview at most three logos, "+N" and a prizes hint. A draft shows
 * nothing anywhere (its page is a 404 and the overview leaves it out).
 */
beforeEach(function (): void {
    Storage::fake('media');
});

/**
 * A published competition of a public event.
 *
 * @return array{0: Competition, 1: string, 2: Brand} the competition, the event's slug, the brand
 */
function prizesPublicCompetition(Brand $brand, array $attributes = []): array
{
    $eventId = competitionPublicEvent($brand->getKey());
    $competition = Competition::factory()->forEvent($eventId)->create(['name' => 'Main Cup', 'slug' => 'main-cup', ...$attributes]);

    return [$competition, 'event-'.strtolower($eventId), $brand];
}

it('shows the prizes in order with a visible sponsor, and the competition\'s sponsors', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('competition', $brand);
    [$competition, $slug] = prizesPublicCompetition($brand);
    $shown = (string) Str::ulid();
    $hidden = (string) Str::ulid();
    competitionFakeSponsorDisplay(
        choices: [new SponsorChoiceData($shown, 'Hexatech', true), new SponsorChoiceData($hidden, 'Retired', false)],
        visible: [$shown => competitionSponsorDisplay($shown, 'Hexatech')],
        byCompetition: [$competition->id => [competitionSponsorDisplay($shown, 'Hexatech')]],
    );
    app(SaveCompetitionPrizes::class)->handle($competition, competitionPrizes(
        ['placement' => '1. Platz', 'prize' => '50 € Gutschein', 'sponsorId' => $shown],
        ['placement' => 'Platz 2–4', 'prize' => 'Mauspad', 'description' => 'Für alle drei.', 'sponsorId' => $hidden],
    ));

    $this->get("/events/{$slug}/tournaments/main-cup")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('competition/Competition')
            ->has('page.prizes', 2)
            ->where('page.prizes.0.placement', '1. Platz')
            ->where('page.prizes.0.prize', '50 € Gutschein')
            ->where('page.prizes.0.sponsor.name', 'Hexatech')
            ->where('page.prizes.1.placement', 'Platz 2–4')
            ->where('page.prizes.1.description', 'Für alle drei.')
            // The hidden sponsor leaves its prize card without "provided by".
            ->where('page.prizes.1.sponsor', null)
            ->where('page.sponsors.0.name', 'Hexatech'));
});

it('shows prizes without any sponsor where Sponsoring is off for the brand', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('competition', $brand);
    [$competition, $slug] = prizesPublicCompetition($brand);
    $sponsorId = (string) Str::ulid();
    competitionFakeSponsorDisplay(choices: [new SponsorChoiceData($sponsorId, 'Hexatech', true)]);
    app(SaveCompetitionPrizes::class)->handle($competition, competitionPrizes(['sponsorId' => $sponsorId]));

    // The real binding from here on: Sponsoring is installed but off for the brand.
    app()->forgetInstance(SponsorDisplay::class);

    $this->get("/events/{$slug}/tournaments/main-cup")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->has('page.prizes', 1)
            ->where('page.prizes.0.sponsor', null)
            ->has('page.sponsors', 0));
});

it('keeps prizes and sponsors on a cancelled competition\'s page', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('competition', $brand);
    [$competition, $slug] = prizesPublicCompetition($brand, ['status' => CompetitionStatus::Cancelled]);
    competitionFakeSponsorDisplay(byCompetition: [$competition->id => [competitionSponsorDisplay((string) Str::ulid(), 'Hexatech')]]);
    app(SaveCompetitionPrizes::class)->handle($competition, competitionPrizes(['placement' => '1. Platz']));

    $this->get("/events/{$slug}/tournaments/main-cup")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->has('page.prizes', 1)->has('page.sponsors', 1));
});

it('drops a picture the library no longer serves', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('competition', $brand);
    [$competition, $slug] = prizesPublicCompetition($brand);
    $kept = competitionPrizePicture($brand);
    $gone = competitionPrizePicture($brand);
    $protected = competitionPrizePicture($brand);
    app(SaveCompetitionPrizes::class)->handle($competition, competitionPrizes(
        ['placement' => 'A', 'imageMediaId' => $kept],
        ['placement' => 'B', 'imageMediaId' => $gone],
        ['placement' => 'C', 'imageMediaId' => $protected],
    ));
    MediaItem::withoutBrandScope()->whereKey($gone)->delete();
    app(RequestMemo::class)->forgetPrefix('media-item:');
    MediaItem::withoutBrandScope()->whereKey($protected)->update(['access' => MediaAccess::Protected->value]);
    app(RequestMemo::class)->forgetPrefix('media-item:');

    $this->get("/events/{$slug}/tournaments/main-cup")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('page.prizes.0.imageUrl', fn (?string $url): bool => is_string($url) && $url !== '')
            ->where('page.prizes.1.imageUrl', null)
            ->where('page.prizes.2.imageUrl', null));
});

it('puts at most three sponsor logos, the rest as a count and a prizes hint on the overview, and leaves drafts out', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('competition', $brand);
    [$competition, $slug] = prizesPublicCompetition($brand);
    $draft = Competition::factory()->forEvent($competition->event_id)->unpublished()->create(['name' => 'Draft Cup', 'slug' => 'draft-cup']);
    $plain = Competition::factory()->forEvent($competition->event_id)->create(['name' => 'Plain Cup', 'slug' => 'plain-cup']);
    competitionFakeSponsorDisplay(byCompetition: [
        $competition->id => array_map(
            static fn (int $n): SponsorDisplayData => competitionSponsorDisplay((string) Str::ulid(), "Sponsor {$n}"),
            range(1, 5),
        ),
        $draft->id => [competitionSponsorDisplay((string) Str::ulid(), 'Never shown')],
    ]);
    app(SaveCompetitionPrizes::class)->handle($competition, competitionPrizes(['placement' => '1. Platz']));
    app(SaveCompetitionPrizes::class)->handle($draft, competitionPrizes(['placement' => '1. Platz']));

    $this->get("/events/{$slug}/tournaments")
        ->assertOk()
        ->assertInertia(function (AssertableInertia $page) use ($competition, $plain): void {
            $cards = collect($page->toArray()['props']['page']['competitions'])->keyBy('slug');

            expect($cards->keys()->sort()->values()->all())->toBe([$competition->slug, $plain->slug])
                ->and(array_column($cards[$competition->slug]['sponsors'], 'name'))->toBe(['Sponsor 1', 'Sponsor 2', 'Sponsor 3'])
                ->and($cards[$competition->slug]['moreSponsors'])->toBe(2)
                ->and($cards[$competition->slug]['hasPrizes'])->toBeTrue()
                ->and($cards[$plain->slug]['sponsors'])->toBe([])
                ->and($cards[$plain->slug]['moreSponsors'])->toBe(0)
                ->and($cards[$plain->slug]['hasPrizes'])->toBeFalse();
        });

    $this->app->forgetScopedInstances();

    $this->get("/events/{$slug}/tournaments/draft-cup")->assertNotFound();
});
