<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Konventix\Platform\Models\Brand;
use Konventix\Sponsoring\Actions\SyncEventSponsors;
use Konventix\Sponsoring\Models\EventSponsor;
use Konventix\Sponsoring\Models\EventSummary;
use Konventix\Sponsoring\Models\Sponsor;
use Konventix\Sponsoring\Queries\VisibleSponsors;

/**
 * An event's ordered pick of its brand's sponsors (D-SPO-03) and the one
 * rule every public surface shows it by (D-SPO-04): a sponsor is shown
 * while active, or once the event has ended; a block has no event and shows
 * active sponsors only.
 */
function sponsoringSelectionOf(string $eventId): array
{
    return EventSponsor::withoutBrandScope()->where('event_id', $eventId)->orderBy('position')->pluck('sponsor_id')->all();
}

it('saves the selection in the given order and replaces it wholesale', function (): void {
    $brand = $this->withBrand();
    $summary = EventSummary::query()->where('event_id', sponsoringEvent($brand))->firstOrFail();
    [$a, $b, $c] = Sponsor::factory()->count(3)->create()->all();

    app(SyncEventSponsors::class)->handle($summary, [$c->id, $a->id]);
    expect(sponsoringSelectionOf($summary->event_id))->toBe([$c->id, $a->id]);

    app(SyncEventSponsors::class)->handle($summary, [$b->id]);
    expect(sponsoringSelectionOf($summary->event_id))->toBe([$b->id]);

    app(SyncEventSponsors::class)->handle($summary, []);
    expect(sponsoringSelectionOf($summary->event_id))->toBe([]);
});

it('refuses a duplicate and another brand\'s sponsor and keeps the previous selection', function (): void {
    $brand = $this->withBrand();
    $summary = EventSummary::query()->where('event_id', sponsoringEvent($brand))->firstOrFail();
    $mine = Sponsor::factory()->create();
    app(SyncEventSponsors::class)->handle($summary, [$mine->id]);

    $other = Brand::factory()->create(['operator_id' => $brand->operator_id, 'slug' => 'spo-selection-other']);
    $this->withBrand($other);
    $foreign = Sponsor::factory()->create();
    $this->withBrand($brand);

    foreach ([[$mine->id, $mine->id], [$foreign->id], [(string) Str::ulid()]] as $attempt) {
        expect(fn () => app(SyncEventSponsors::class)->handle($summary, $attempt))
            ->toThrow(fn (ValidationException $e) => expect($e->errors())->toHaveKey('sponsorIds'));
    }

    expect(sponsoringSelectionOf($summary->event_id))->toBe([$mine->id]);
});

it('shows a chosen sponsor while active, and an inactive one only from the event\'s end on', function (): void {
    $brand = $this->withBrand();
    $eventId = sponsoringEvent($brand);
    $active = Sponsor::factory()->create(['name' => 'Active']);
    $inactive = Sponsor::factory()->inactive()->create(['name' => 'Inactive']);
    app(SyncEventSponsors::class)->handle(EventSummary::query()->where('event_id', $eventId)->firstOrFail(), [$inactive->id, $active->id]);

    $visible = fn (string $at): array => array_map(
        fn (Sponsor $sponsor): string => $sponsor->name,
        app(VisibleSponsors::class)->forEvent($eventId, CarbonImmutable::parse($at, 'UTC')),
    );

    // Derivation: the event ends 2026-11-22 17:00:00Z (sponsoringEvent()).
    expect($visible('2026-11-21 12:00:00'))->toBe(['Active'])
        ->and($visible('2026-11-22 16:59:59'))->toBe(['Active'])
        ->and($visible('2026-11-22 17:00:00'))->toBe(['Inactive', 'Active'])
        ->and($visible('2027-01-01 00:00:00'))->toBe(['Inactive', 'Active']);
});

it('treats an event with no summary as not ended, and shows its active sponsors only', function (): void {
    $this->withBrand();
    // Never announced: an event that predates the deploy and the backfill.
    $eventId = (string) Str::ulid();
    $active = Sponsor::factory()->create(['name' => 'Active']);
    $inactive = Sponsor::factory()->inactive()->create(['name' => 'Inactive']);

    foreach ([$inactive, $active] as $position => $sponsor) {
        (new EventSponsor(['event_id' => $eventId, 'sponsor_id' => $sponsor->id, 'position' => $position]))->save();
    }

    $names = array_map(
        fn (Sponsor $sponsor): string => $sponsor->name,
        app(VisibleSponsors::class)->forEvent($eventId, CarbonImmutable::parse('2099-01-01 00:00:00', 'UTC')),
    );

    expect($names)->toBe(['Active']);
});

it('keeps a block\'s order and drops inactive, unknown and other brands\' sponsors', function (): void {
    $brand = $this->withBrand();
    $a = Sponsor::factory()->create(['name' => 'A']);
    $b = Sponsor::factory()->create(['name' => 'B']);
    $inactive = Sponsor::factory()->inactive()->create();

    $other = Brand::factory()->create(['operator_id' => $brand->operator_id, 'slug' => 'spo-block-other']);
    $this->withBrand($other);
    $foreign = Sponsor::factory()->create();
    $this->withBrand($brand);

    $names = array_map(
        fn (Sponsor $sponsor): string => $sponsor->name,
        app(VisibleSponsors::class)->activeAmong([$b->id, (string) Str::ulid(), $foreign->id, $inactive->id, $a->id]),
    );

    expect($names)->toBe(['B', 'A']);
});
