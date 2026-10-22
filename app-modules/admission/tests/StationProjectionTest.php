<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Konventix\Admission\Models\EventStation;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Models\Brand;
use Konventix\Resources\Actions\PublishPlan;
use Konventix\Resources\Actions\UnpublishPlan;
use Konventix\Resources\Enums\StationType;
use Konventix\Resources\Events\StationChanged;
use Konventix\Resources\Models\Plan;
use Konventix\Resources\Models\Station;

/**
 * D-ADM-09 (#620): Admission keeps its own read model of the stations on the
 * events' hall plans, fed by Resources' `StationChanged` only (ADR-0086 point
 * 4) and keyed by the station id alone — the row's id is the station's id, so
 * a redelivery, a replay, a station announced under another brand and a rival
 * insert all end in one row (the #589/#605 lesson). Local helpers are
 * prefixed `stationProjection*`.
 */
function stationProjectionChanged(string $brandId, string $eventId, array $overrides = []): StationChanged
{
    return new StationChanged(...array_merge([
        'stationId' => (string) Str::ulid(),
        'planId' => (string) Str::ulid(),
        'eventId' => $eventId,
        'brandId' => $brandId,
        'name' => 'Einlass Nord',
        'type' => 'checkin',
        'active' => true,
        'published' => true,
        'removed' => false,
    ], $overrides));
}

it('projects a station from StationChanged, with its brand from the payload', function (): void {
    $brand = $this->withBrand();
    $eventId = (string) Str::ulid();
    $changed = stationProjectionChanged($brand->id, $eventId, ['name' => 'Getränkeausgabe', 'type' => 'pickup']);

    // On the admin host no brand resolves; the listener must not need one.
    app(BrandContext::class)->forget();
    event($changed);

    $row = EventStation::withoutBrandScope()->sole();

    expect($row->id)->toBe($changed->stationId)
        ->and($row->brand_id)->toBe($brand->id)
        ->and($row->event_id)->toBe($eventId)
        ->and($row->plan_id)->toBe($changed->planId)
        ->and($row->name)->toBe('Getränkeausgabe')
        ->and($row->type)->toBe('pickup')
        ->and($row->active)->toBeTrue()
        ->and($row->published)->toBeTrue()
        ->and($row->removed)->toBeFalse()
        ->and($row->isOnPlan())->toBeTrue()
        ->and($row->isPickup())->toBeTrue();
});

it('keeps one row per station and follows its last standing: renamed, withdrawn, switched off, removed, back', function (): void {
    $brand = $this->withBrand();
    $eventId = (string) Str::ulid();
    $stationId = (string) Str::ulid();
    $announce = fn (array $overrides = []) => event(stationProjectionChanged($brand->id, $eventId, ['stationId' => $stationId, ...$overrides]));
    $row = fn (): EventStation => EventStation::withoutBrandScope()->sole();

    $announce();
    expect($row()->name)->toBe('Einlass Nord')->and($row()->isOnPlan())->toBeTrue();

    $announce(['name' => 'Einlass Süd']);
    expect($row()->name)->toBe('Einlass Süd');

    $announce(['name' => 'Einlass Süd', 'published' => false]);
    expect($row()->published)->toBeFalse()->and($row()->isOnPlan())->toBeFalse();

    $announce(['name' => 'Einlass Süd', 'active' => false]);
    expect($row()->active)->toBeFalse()->and($row()->isOnPlan())->toBeFalse();

    // A removed station keeps its row, flagged, so a door bound to it can say so.
    $announce(['name' => 'Einlass Süd', 'removed' => true]);
    expect($row()->removed)->toBeTrue()->and($row()->isOnPlan())->toBeFalse();

    // Derivation: five announcements for one station id are one row.
    expect(EventStation::withoutBrandScope()->count())->toBe(1);

    // And it comes back with the same id.
    $announce(['name' => 'Einlass Süd']);
    expect($row()->isOnPlan())->toBeTrue();
});

it('changes nothing on a redelivery', function (): void {
    $brand = $this->withBrand();
    $changed = stationProjectionChanged($brand->id, (string) Str::ulid());

    event($changed);
    $stamp = '2026-01-01 00:00:00';
    EventStation::withoutBrandScope()->update(['updated_at' => $stamp]);

    event($changed);
    event($changed);

    // Derivation: a redelivery finds the row clean and never saves, so the stamp stays.
    expect(EventStation::withoutBrandScope()->count())->toBe(1)
        ->and(EventStation::withoutBrandScope()->sole()->updated_at->format('Y-m-d H:i:s'))->toBe($stamp);
});

it('finds the row by the station id alone, even announced under another brand or event', function (): void {
    $brand = $this->withBrand();
    $other = Brand::factory()->create();
    $eventId = (string) Str::ulid();
    $first = stationProjectionChanged($brand->id, $eventId);

    event($first);
    // A replay or a fixture names the station for another brand and event: the
    // station id is the key and the latest announcement stands.
    $laterEvent = (string) Str::ulid();
    event(stationProjectionChanged($other->id, $laterEvent, ['stationId' => $first->stationId, 'name' => 'Moved']));

    $row = EventStation::withoutBrandScope()->sole();

    expect($row->id)->toBe($first->stationId)
        ->and($row->brand_id)->toBe($other->id)
        ->and($row->event_id)->toBe($laterEvent)
        ->and($row->name)->toBe('Moved');
});

it('survives a writer that inserts the row between the read and the write', function (): void {
    $brand = $this->withBrand();
    $changed = stationProjectionChanged($brand->id, (string) Str::ulid(), ['name' => 'Einlass Nord']);
    $raced = false;

    // After the projector has read "no row", a rival writer commits one.
    DB::listen(function ($query) use (&$raced, $brand, $changed): void {
        if (! $raced && str_contains($query->sql, 'select') && str_contains($query->sql, 'admission_event_stations')) {
            $raced = true;
            DB::table('admission_event_stations')->insert([
                'id' => $changed->stationId,
                'brand_id' => $brand->id,
                'event_id' => $changed->eventId,
                'plan_id' => $changed->planId,
                'name' => 'Rival',
                'type' => 'infopoint',
                'active' => false,
                'published' => false,
                'removed' => false,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    });

    event($changed);

    $row = EventStation::withoutBrandScope()->sole();

    // Derivation: the rival's insert collided on the key; the projector's
    // facts landed on the row the rival left.
    expect($raced)->toBeTrue()
        ->and($row->id)->toBe($changed->stationId)
        ->and($row->name)->toBe('Einlass Nord')
        ->and($row->type)->toBe('checkin')
        ->and($row->isOnPlan())->toBeTrue();
});

it('learns the stations drawn before it listened from resources:replay-stations, and a second replay changes nothing', function (): void {
    $this->withBrand();
    $plan = Plan::factory()->create(['published_at' => now()]);
    $pickup = Station::factory()->forPlan($plan)->ofType(StationType::Pickup)->published()->create(['name' => 'Infopoint']);
    $checkin = Station::factory()->forPlan($plan)->ofType(StationType::Checkin)->published()->create(['name' => 'Einlass Nord']);

    expect(EventStation::withoutBrandScope()->count())->toBe(0);

    $this->artisan('resources:replay-stations')->assertSuccessful();

    $rows = EventStation::withoutBrandScope()->orderBy('name')->get();

    expect($rows->pluck('name')->all())->toBe(['Einlass Nord', 'Infopoint'])
        ->and($rows->pluck('id')->sort()->values()->all())->toBe(collect([$pickup->id, $checkin->id])->sort()->values()->all())
        ->and($rows->every(fn (EventStation $row): bool => $row->brand_id === $plan->brand_id && $row->event_id === $plan->event_id && $row->isOnPlan()))->toBeTrue();

    $this->artisan('resources:replay-stations')->assertSuccessful();

    expect(EventStation::withoutBrandScope()->count())->toBe(2);
});

it('follows a station drawn, published, withdrawn and removed on the real hall plan', function (): void {
    $brand = $this->withBrand();
    $eventId = seatingEvent($brand);
    $plan = seatingPlan($eventId);
    $desk = seatingStation('Einlass Nord', ['stationType' => 'checkin']);

    // Drawn on a draft plan: Admission knows it, but it is not on the plan yet.
    seatingSave($plan, seatingDocument([$desk]));
    $row = EventStation::withoutBrandScope()->sole();
    expect($row->id)->toBe($desk['id'])
        ->and($row->event_id)->toBe($eventId)
        ->and($row->published)->toBeFalse()
        ->and($row->isOnPlan())->toBeFalse();

    app(PublishPlan::class)->handle($plan->fresh());
    expect(EventStation::withoutBrandScope()->sole()->isOnPlan())->toBeTrue();

    app(UnpublishPlan::class)->handle($plan->fresh());
    expect(EventStation::withoutBrandScope()->sole()->isOnPlan())->toBeFalse();

    app(PublishPlan::class)->handle($plan->fresh());
    seatingSave($plan->fresh(), seatingDocument([]));

    // Removed from the document: the row stays, flagged.
    $gone = EventStation::withoutBrandScope()->sole();
    expect($gone->removed)->toBeTrue()->and($gone->isOnPlan())->toBeFalse();
});

it('keeps nothing personal: the read model is the station and where it stands', function (): void {
    expect(Schema::getColumnListing('admission_event_stations'))->toEqualCanonicalizing([
        'id', 'brand_id', 'event_id', 'plan_id', 'name', 'type', 'active', 'published', 'removed', 'created_at', 'updated_at',
    ]);
});
