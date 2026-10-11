<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Konventix\Platform\Data\SponsorChoiceData;
use Konventix\Platform\Data\SponsorDisplayData;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Sponsors\SponsorDisplay;
use Konventix\Sponsoring\Actions\CreateSponsor;
use Konventix\Sponsoring\Actions\SyncCompetitionSponsors;
use Konventix\Sponsoring\Models\CompetitionSummary;
use Konventix\Sponsoring\Models\Sponsor;
use Konventix\Sponsoring\Support\SponsoringSponsorDisplay;

/**
 * Sponsoring's answer to Platform's `SponsorDisplay` (competition sponsors
 * and prizes design D-CSP-04, D-CSP-05): the brand's choices for a picker,
 * a prize's sponsors and a competition's sponsors, by D-SPO-04 — active, or
 * every one once the competition's event has ended — and nothing at all
 * where Sponsoring is off.
 */
beforeEach(function (): void {
    Storage::fake('media');
});

/** @return array{0: Brand, 1: string, 2: Sponsor, 3: Sponsor} brand, event id, an active sponsor, an inactive one */
function sponsoringDisplayFixture(Brand $brand): array
{
    $create = app(CreateSponsor::class);
    $active = $create->handle((string) $brand->getKey(), sponsoringInput(sponsoringLogo($brand), ['name' => 'Hexatech', 'url' => 'https://hexatech.example']));
    $retired = $create->handle((string) $brand->getKey(), sponsoringInput(sponsoringLogo($brand), ['name' => 'Retired', 'active' => false]));

    return [$brand, sponsoringEvent($brand), $active, $retired];
}

it('is the bound SponsorDisplay', function (): void {
    $this->withBrand();

    expect(app(SponsorDisplay::class))->toBeInstanceOf(SponsoringSponsorDisplay::class);
});

it('answers nothing where Sponsoring is off', function (): void {
    $brand = $this->withBrand();
    [, $eventId, $active] = sponsoringDisplayFixture($brand);
    $display = app(SponsorDisplay::class);

    expect($display->choices((string) $brand->getKey()))->toBe([])
        ->and($display->forIds((string) $brand->getKey(), $eventId, [$active->id], now()))->toBe([])
        ->and($display->forCompetitions((string) $brand->getKey(), $eventId, ['c1'], now()))->toBe(['c1' => []]);
});

it('offers the brand\'s sponsors by name, inactive ones included, never another brand\'s', function (): void {
    $brand = $this->withBrand();
    sponsoringDisplayFixture($brand);
    $this->activateModule('sponsoring', $brand);
    $other = Brand::factory()->create(['operator_id' => $brand->operator_id, 'slug' => 'spo-display-other']);
    $this->withBrand($other);
    Sponsor::factory()->create(['name' => 'Foreign']);

    $choices = app(SponsorDisplay::class)->choices((string) $brand->getKey());

    expect(array_map(static fn (SponsorChoiceData $choice): array => [$choice->name, $choice->active], $choices))
        ->toBe([['Hexatech', true], ['Retired', false]]);
});

it('shows a prize\'s inactive sponsor only once the event has ended, and never another brand\'s or an unknown one', function (): void {
    $brand = $this->withBrand();
    [, $eventId, $active, $retired] = sponsoringDisplayFixture($brand);
    $this->activateModule('sponsoring', $brand);
    $other = Brand::factory()->create(['operator_id' => $brand->operator_id, 'slug' => 'spo-display-foreign-ids']);
    $this->withBrand($other);
    $foreign = Sponsor::factory()->create(['name' => 'Foreign']);
    $this->withBrand($brand);
    $display = app(SponsorDisplay::class);
    $ids = [$retired->id, $foreign->id, $active->id, (string) Str::ulid()];

    // Derivation: sponsoringEvent() ends 2026-11-22 17:00Z.
    $running = $display->forIds((string) $brand->getKey(), $eventId, $ids, CarbonImmutable::parse('2026-11-21 12:00:00', 'UTC'));
    $ended = $display->forIds((string) $brand->getKey(), $eventId, $ids, CarbonImmutable::parse('2026-11-22 17:00:00', 'UTC'));

    expect($running)->not->toHaveKey($foreign->id)
        ->and($ended)->not->toHaveKey($foreign->id)
        ->and(array_keys($running))->toBe([$active->id])
        ->and($running[$active->id])->toBeInstanceOf(SponsorDisplayData::class)
        ->and($running[$active->id]->url)->toBe('https://hexatech.example')
        ->and(array_keys($ended))->toBe([$retired->id, $active->id]);
});

it('lists each competition\'s sponsors in its order by the same rule, with every asked competition as a key', function (): void {
    $brand = $this->withBrand();
    [, $eventId, $active, $retired] = sponsoringDisplayFixture($brand);
    $this->activateModule('sponsoring', $brand);
    $competitionId = sponsoringCompetition($brand, $eventId);
    app(SyncCompetitionSponsors::class)->handle(
        CompetitionSummary::withoutBrandScope()->where('competition_id', $competitionId)->firstOrFail(),
        [$retired->id, $active->id],
    );
    $display = app(SponsorDisplay::class);
    $names = static fn (array $sponsors): array => array_map(static fn (SponsorDisplayData $sponsor): string => $sponsor->name, $sponsors);
    $none = (string) Str::ulid();

    $running = $display->forCompetitions((string) $brand->getKey(), $eventId, [$competitionId, $none], CarbonImmutable::parse('2026-11-21 12:00:00', 'UTC'));
    $ended = $display->forCompetitions((string) $brand->getKey(), $eventId, [$competitionId], CarbonImmutable::parse('2026-11-23 00:00:00', 'UTC'));

    expect($names($running[$competitionId]))->toBe(['Hexatech'])
        ->and($running[$none])->toBe([])
        ->and($names($ended[$competitionId]))->toBe(['Retired', 'Hexatech']);
});
