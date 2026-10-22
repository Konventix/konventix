<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Konventix\Admission\Models\EventStation;

// The expiry below is a fixed instant; without a frozen clock this file goes
// red the moment that instant passes (EnsureEntranceDevice answers 401).
beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-10-16 18:00:00', 'UTC'));
});

/**
 * What a freshly paired device learns from its first sync (entrance PWA
 * design §5.2, §6.1): the event, the door and its own label, so nobody types
 * an event id by hand. PII-free like the rest of the delta.
 */
it('tells the device its event, checkpoint and label', function (): void {
    $brand = $this->withBrand();
    $lane = entranceTestLane();
    ticketEventSummary($brand, $lane['eventId'], ['name' => 'Kon Fest 2026', 'timezone' => 'Europe/Berlin']);
    $lane['checkpoint']->forceFill(['name' => 'North gate'])->save();
    $lane['device']->forceFill(['label' => 'Tablet 1'])->save();

    $response = $this->getJson('/api/entrance/delta?since=0', entranceTestHeaders($lane['token']))->assertOk();

    // Derivation: names come from the event summary, the checkpoint row and
    // the device row; the legacy lane has no expiry and its door no station.
    expect($response->json('event'))->toBe(['id' => $lane['eventId'], 'name' => 'Kon Fest 2026', 'timezone' => 'Europe/Berlin'])
        ->and($response->json('checkpoint'))->toBe(['id' => $lane['checkpoint']->id, 'name' => 'North gate', 'hands_over_pickups' => false, 'station' => null])
        ->and($response->json('device'))->toBe(['label' => 'Tablet 1', 'expires_at' => null]);
});

it('tells a device at a pickup point that it may hand over pickups (ADR-0087 point 6)', function (): void {
    $this->withBrand();
    $lane = entranceTestLane();
    $lane['checkpoint']->forceFill(['hands_over_pickups' => true])->save();

    $this->getJson('/api/entrance/delta?since=0', entranceTestHeaders($lane['token']))
        ->assertOk()
        ->assertJsonPath('checkpoint.hands_over_pickups', true);
});

it('reports the expiry as an instant, and falls back to the event id without an event summary', function (): void {
    $this->withBrand();
    $lane = entranceTestLane();
    $expiry = CarbonImmutable::parse('2026-10-17 06:00:00', 'UTC');
    $lane['device']->forceFill(['expires_at' => $expiry])->save();

    $response = $this->getJson('/api/entrance/delta?since=0', entranceTestHeaders($lane['token']))->assertOk();

    expect(CarbonImmutable::parse((string) $response->json('device.expires_at'))->equalTo($expiry))->toBeTrue()
        ->and($response->json('event.id'))->toBe($lane['eventId'])
        ->and($response->json('event.name'))->toBe($lane['eventId'])
        ->and($response->json('event.timezone'))->toBe((string) config('app.timezone'));
});

it('answers only for the device\'s own event', function (): void {
    $brand = $this->withBrand();
    $mine = entranceTestLane();
    $other = entranceTestLane();
    ticketEventSummary($brand, $mine['eventId'], ['name' => 'Mine']);
    ticketEventSummary($brand, $other['eventId'], ['name' => 'Other']);

    $response = $this->getJson('/api/entrance/delta?since=0', entranceTestHeaders($mine['token']))->assertOk();

    expect($response->json('event.name'))->toBe('Mine')
        ->and($response->getContent())->not->toContain('Other');
});

/**
 * D-ADM-09 (#620): the delta tells the device where on the plan its door
 * stands — the station's name and type, nothing else — and nothing once the
 * station has left the plan.
 */
it('tells the device the station its door stands at, by name and type only', function (): void {
    $this->withBrand();
    $lane = entranceTestLane();
    $station = EventStation::factory()->forEvent($lane['eventId'])->create(['name' => 'Einlass Nord']);
    $lane['checkpoint']->forceFill(['station_id' => $station->id])->save();

    $response = $this->getJson('/api/entrance/delta?since=0', entranceTestHeaders($lane['token']))->assertOk();

    // Derivation: no station id, plan id or brand id travels — the device
    // holds none of them and has no use for them.
    expect($response->json('checkpoint.station'))->toBe(['name' => 'Einlass Nord', 'type' => 'checkin'])
        ->and($response->getContent())->not->toContain($station->id)
        ->and($response->getContent())->not->toContain($station->plan_id);
});

it('tells the device no station once its station left the plan, and the station again when it is back', function (string $state): void {
    $this->withBrand();
    $lane = entranceTestLane();
    $factory = EventStation::factory()->forEvent($lane['eventId']);
    $station = match ($state) {
        'withdrawn' => $factory->withdrawn()->create(),
        'switched off' => $factory->inactive()->create(),
        'removed' => $factory->removed()->create(),
    };
    $lane['checkpoint']->forceFill(['station_id' => $station->id])->save();

    $this->getJson('/api/entrance/delta?since=0', entranceTestHeaders($lane['token']))
        ->assertOk()
        ->assertJsonPath('checkpoint.station', null);

    // The binding stayed: the station coming back is shown again.
    $station->forceFill(['published' => true, 'active' => true, 'removed' => false])->save();

    $this->getJson('/api/entrance/delta?since=0', entranceTestHeaders($lane['token']))
        ->assertOk()
        ->assertJsonPath('checkpoint.station.name', $station->name);
})->with(['withdrawn', 'switched off', 'removed']);

it('tells a device no station for an id the read model does not know, or one of another event or brand', function (): void {
    $this->withBrand();
    $lane = entranceTestLane();
    $elsewhere = EventStation::factory()->create(['event_id' => (string) Str::ulid()]);
    $foreign = EventStation::factory()->forEvent($lane['eventId'])->create();
    $foreign->forceFill(['brand_id' => ticketOperatorBrand()->id])->save();

    foreach ([(string) Str::ulid(), $elsewhere->id, $foreign->id] as $stationId) {
        $lane['checkpoint']->forceFill(['station_id' => $stationId])->save();

        $this->getJson('/api/entrance/delta?since=0', entranceTestHeaders($lane['token']))
            ->assertOk()
            ->assertJsonPath('checkpoint.station', null);
    }
});
