<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Konventix\Identity\Models\User;
use Konventix\Platform\Caching\RequestMemo;
use Konventix\Platform\Hub\HubCard;
use Konventix\Platform\Hub\HubRegistry;
use Konventix\Platform\Media\MediaLibrary;
use Konventix\Platform\Models\MediaItem;
use Konventix\Sponsoring\Actions\CreateSponsor;
use Konventix\Sponsoring\Actions\SyncEventSponsors;
use Konventix\Sponsoring\Data\PublicSponsorData;
use Konventix\Sponsoring\Data\SponsorsCardData;
use Konventix\Sponsoring\Models\EventSummary;
use Konventix\Sponsoring\Models\Sponsor;

/**
 * The live hub's Sponsors card (event sponsors design §5, D-SPO-06): the
 * running event's sponsors in the event's order, both logo URLs resolved on
 * the server, D-SPO-04's rule — and no card at all when nothing is visible.
 * Placement and visibility per event are the hub layout editor's, which
 * lists every registered key by itself.
 */
beforeEach(function (): void {
    Storage::fake('media');
});

function sponsoringHubCard(): HubCard
{
    $card = app(HubRegistry::class)->all()->first(fn ($item): bool => $item->key === 'sponsoring.sponsors');

    expect($card)->toBeInstanceOf(HubCard::class);

    return $card;
}

it('registers the card and shows it only where Sponsoring is on', function (): void {
    $brand = $this->withBrand();
    $user = User::factory()->create();
    $visibleKeys = fn (): array => app(HubRegistry::class)->visibleCards($user)->pluck('key')->all();

    expect(sponsoringHubCard()->component)->toBe('sponsoring/hub/SponsorsCard')
        ->and($visibleKeys())->not->toContain('sponsoring.sponsors');

    $this->activateModule('sponsoring', $brand);

    expect($visibleKeys())->toContain('sponsoring.sponsors');
});

it('lists the event\'s visible sponsors in its order with both logo URLs, inactive ones from the end on', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('sponsoring', $brand);
    $eventId = sponsoringEvent($brand);
    $light = sponsoringLogo($brand);
    $dark = sponsoringLogo($brand);
    $create = app(CreateSponsor::class);
    $hexatech = $create->handle((string) $brand->getKey(), sponsoringInput($light, ['name' => 'Hexatech', 'logoDarkMediaId' => $dark]));
    $northwind = $create->handle((string) $brand->getKey(), sponsoringInput(sponsoringLogo($brand), ['name' => 'Northwind', 'url' => 'https://northwind.example']));
    $retired = $create->handle((string) $brand->getKey(), sponsoringInput(sponsoringLogo($brand), ['name' => 'Retired', 'active' => false]));
    app(SyncEventSponsors::class)->handle(EventSummary::query()->where('event_id', $eventId)->firstOrFail(), [$northwind->id, $retired->id, $hexatech->id]);

    $user = User::factory()->create();
    $payload = fn (): ?SponsorsCardData => (sponsoringHubCard()->payload)(hubActiveEventFor($brand, $user, $eventId, (string) Str::ulid()), $user);
    $names = fn (SponsorsCardData $card): array => array_map(fn (PublicSponsorData $sponsor): string => $sponsor->name, $card->sponsors);
    $library = app(MediaLibrary::class);

    // Derivation: the event ends 2026-11-22 17:00Z (sponsoringEvent()).
    $this->travelTo(CarbonImmutable::parse('2026-11-21 12:00:00', 'UTC'));
    $running = $payload();

    expect($running)->toBeInstanceOf(SponsorsCardData::class)
        ->and($names($running))->toBe(['Northwind', 'Hexatech'])
        ->and($running->sponsors[0]->url)->toBe('https://northwind.example')
        ->and($running->sponsors[0]->logoDarkUrl)->toBeNull()
        ->and($running->sponsors[1]->logoUrl)->toBe($library->urlFor($light))
        ->and($running->sponsors[1]->logoDarkUrl)->toBe($library->urlFor($dark));

    $this->travelTo(CarbonImmutable::parse('2026-11-22 17:00:00', 'UTC'));

    expect($names($payload()))->toBe(['Northwind', 'Retired', 'Hexatech']);
});

it('withdraws the card while the event shows no sponsor', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('sponsoring', $brand);
    $eventId = sponsoringEvent($brand);
    $retired = Sponsor::factory()->inactive()->create();
    app(SyncEventSponsors::class)->handle(EventSummary::query()->where('event_id', $eventId)->firstOrFail(), [$retired->id]);
    $user = User::factory()->create();

    $this->travelTo(CarbonImmutable::parse('2026-11-21 12:00:00', 'UTC'));

    expect((sponsoringHubCard()->payload)(hubActiveEventFor($brand, $user, $eventId, (string) Str::ulid()), $user))->toBeNull()
        // An event with no selection at all.
        ->and((sponsoringHubCard()->payload)(hubActiveEventFor($brand, $user, (string) Str::ulid(), (string) Str::ulid()), $user))->toBeNull();
});

it('leaves out a sponsor whose light logo is gone, drops only the dark logo when it is gone, and withdraws the card when every logo is gone', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('sponsoring', $brand);
    $eventId = sponsoringEvent($brand);
    $lightGone = sponsoringLogo($brand);
    $darkGone = sponsoringLogo($brand);
    $create = app(CreateSponsor::class);
    $noLight = $create->handle((string) $brand->getKey(), sponsoringInput($lightGone, ['name' => 'No light']));
    $keeper = $create->handle((string) $brand->getKey(), sponsoringInput(sponsoringLogo($brand), ['name' => 'Keeper', 'logoDarkMediaId' => $darkGone]));
    app(SyncEventSponsors::class)->handle(EventSummary::query()->where('event_id', $eventId)->firstOrFail(), [$noLight->id, $keeper->id]);
    $user = User::factory()->create();
    $payload = fn (): ?SponsorsCardData => (sponsoringHubCard()->payload)(hubActiveEventFor($brand, $user, $eventId, (string) Str::ulid()), $user);

    $this->travelTo(CarbonImmutable::parse('2026-11-21 12:00:00', 'UTC'));

    MediaItem::withoutBrandScope()->whereKey($lightGone)->delete();
    app(RequestMemo::class)->forgetPrefix('media-item:');
    $card = $payload();

    expect(array_map(fn (PublicSponsorData $s): string => $s->name, $card->sponsors))->toBe(['Keeper'])
        ->and($card->sponsors[0]->logoDarkUrl)->not->toBeNull();

    MediaItem::withoutBrandScope()->whereKey($darkGone)->delete();
    app(RequestMemo::class)->forgetPrefix('media-item:');

    expect($payload()->sponsors[0]->logoDarkUrl)->toBeNull();

    MediaItem::withoutBrandScope()->where('brand_id', $brand->getKey())->delete();
    app(RequestMemo::class)->forgetPrefix('media-item:');

    expect($payload())->toBeNull();
});
