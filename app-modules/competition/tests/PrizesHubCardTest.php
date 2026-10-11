<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Konventix\Competition\Actions\SaveCompetitionPrizes;
use Konventix\Competition\Data\PrizesCardCompetitionData;
use Konventix\Competition\Data\PrizesCardData;
use Konventix\Competition\Enums\CompetitionStatus;
use Konventix\Competition\Models\Competition;
use Konventix\Identity\Models\User;
use Konventix\Platform\Data\SponsorChoiceData;
use Konventix\Platform\Hub\HubCard;
use Konventix\Platform\Hub\HubRegistry;

/**
 * The live hub's "Prizes" card (competition sponsors and prizes design §5,
 * D-CSP-09): the running event's published competitions that list prizes,
 * soonest first, each with its compact prize list and a link to its page.
 * Withdrawn when there is nothing to show; placed per event in the existing
 * hub layout editor, which lists every registered key by itself.
 */
function competitionPrizesHubCard(): HubCard
{
    $card = app(HubRegistry::class)->all()->first(fn ($item): bool => $item->key === 'competition.prizes');

    expect($card)->toBeInstanceOf(HubCard::class);

    return $card;
}

it('registers the card and shows it only where Competition is on', function (): void {
    $brand = $this->withBrand();
    $user = User::factory()->create();
    $visibleKeys = fn (): array => app(HubRegistry::class)->visibleCards($user)->pluck('key')->all();

    expect(competitionPrizesHubCard()->component)->toBe('competition/hub/PrizesCard')
        ->and(competitionPrizesHubCard()->label)->toBe('Prizes')
        ->and($visibleKeys())->not->toContain('competition.prizes');

    $this->activateModule('competition', $brand);

    expect($visibleKeys())->toContain('competition.prizes');
});

it('leaves out drafts, cancelled competitions and competitions without prizes, soonest first, with the sponsor', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('competition', $brand);
    $eventId = competitionPublicEvent($brand->getKey());
    $late = Competition::factory()->forEvent($eventId)->create(['name' => 'Late Cup', 'slug' => 'late-cup', 'starts_at' => '2026-11-21 20:00:00']);
    $early = Competition::factory()->forEvent($eventId)->create(['name' => 'Early Cup', 'slug' => 'early-cup', 'starts_at' => '2026-11-21 10:00:00']);
    $draft = Competition::factory()->forEvent($eventId)->unpublished()->create(['name' => 'Draft Cup', 'slug' => 'draft-cup']);
    $cancelled = Competition::factory()->forEvent($eventId)->status(CompetitionStatus::Cancelled)->create(['name' => 'Off Cup', 'slug' => 'off-cup']);
    Competition::factory()->forEvent($eventId)->create(['name' => 'Bare Cup', 'slug' => 'bare-cup']);
    $sponsorId = (string) Str::ulid();
    competitionFakeSponsorDisplay(
        choices: [new SponsorChoiceData($sponsorId, 'Hexatech', true)],
        visible: [$sponsorId => competitionSponsorDisplay($sponsorId, 'Hexatech')],
    );
    $save = app(SaveCompetitionPrizes::class);

    foreach ([$late, $draft, $cancelled] as $competition) {
        $save->handle($competition, competitionPrizes(['placement' => '1. Platz']));
    }
    $save->handle($early, competitionPrizes(['placement' => '1. Platz', 'prize' => 'Headset', 'sponsorId' => $sponsorId], ['placement' => '2. Platz', 'prize' => 'Mauspad']));

    $user = User::factory()->create();
    $card = (competitionPrizesHubCard()->payload)(hubActiveEventFor($brand, $user, $eventId, (string) Str::ulid()), $user);

    expect($card)->toBeInstanceOf(PrizesCardData::class)
        ->and(array_map(static fn (PrizesCardCompetitionData $row): string => $row->name, $card->competitions))->toBe(['Early Cup', 'Late Cup'])
        ->and($card->competitions[0]->url)->toBe('/events/event-'.strtolower($eventId).'/tournaments/early-cup')
        ->and($card->competitions[0]->prizes[0]->prize)->toBe('Headset')
        ->and($card->competitions[0]->prizes[0]->sponsor?->name)->toBe('Hexatech')
        ->and($card->competitions[0]->prizes[1]->sponsor)->toBeNull();
});

it('withdraws the card while no published competition of the event lists a prize', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('competition', $brand);
    $eventId = competitionPublicEvent($brand->getKey());
    Competition::factory()->forEvent($eventId)->create();
    $user = User::factory()->create();

    expect((competitionPrizesHubCard()->payload)(hubActiveEventFor($brand, $user, $eventId, (string) Str::ulid()), $user))->toBeNull()
        ->and((competitionPrizesHubCard()->payload)(hubActiveEventFor($brand, $user, (string) Str::ulid(), (string) Str::ulid()), $user))->toBeNull();
});
