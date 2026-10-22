<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;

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
    // the device row; the legacy lane has no expiry.
    expect($response->json('event'))->toBe(['id' => $lane['eventId'], 'name' => 'Kon Fest 2026', 'timezone' => 'Europe/Berlin'])
        ->and($response->json('checkpoint'))->toBe(['id' => $lane['checkpoint']->id, 'name' => 'North gate', 'hands_over_pickups' => false])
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
