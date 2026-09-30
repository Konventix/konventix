<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Konventix\Admission\Models\EntranceDevice;

/**
 * A device's lifetime (entrance PWA design §5.1): revocation was always a
 * timestamp; expiry is the second way a token stops working. A device with no
 * `expires_at` keeps working forever, as every device did before the column
 * existed, and an expired one gets the same 401 as an unknown token.
 *
 * Every test runs at 2026-10-16 18:00 UTC.
 */
beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-10-16 18:00:00', 'UTC'));
});

it('treats a device with no expiry as usable, as every device was before expiry existed', function (): void {
    $this->withBrand();
    $device = EntranceDevice::factory()->create();

    expect($device->expires_at)->toBeNull()
        ->and($device->isUsableAt(now()->addYears(5)))->toBeTrue();
});

it('is usable strictly before its expiry instant and not from it on', function (): void {
    $this->withBrand();
    $expiry = CarbonImmutable::parse('2026-10-16 20:00:00', 'UTC');
    $device = EntranceDevice::factory()->expiresAt($expiry)->create();

    // Derivation: usable while `expires_at > at`, so the expiry instant itself
    // is already past, one second before it is not.
    expect($device->isUsableAt($expiry->subSecond()))->toBeTrue()
        ->and($device->isUsableAt($expiry))->toBeFalse()
        ->and($device->isUsableAt($expiry->addSecond()))->toBeFalse();
});

it('is never usable once revoked, whatever its expiry', function (): void {
    $this->withBrand();
    $device = EntranceDevice::factory()->revoked()->expiresAt(now()->addDay())->create();

    expect($device->isUsableAt(now()))->toBeFalse();
});

it('answers 401 from the expiry instant on, in the words an unknown token gets', function (): void {
    $this->withBrand();
    $plain = Str::random(48);
    EntranceDevice::factory()->withToken($plain)->expiresAt(CarbonImmutable::parse('2026-10-16 20:00:00', 'UTC'))->create();

    // Derivation: 18:00 and 19:59:59 are before the 20:00 expiry.
    $this->getJson('/api/entrance/signing-keys', entranceTestHeaders($plain))->assertOk();

    $this->travelTo(CarbonImmutable::parse('2026-10-16 19:59:59', 'UTC'));
    $this->getJson('/api/entrance/signing-keys', entranceTestHeaders($plain))->assertOk();

    $this->travelTo(CarbonImmutable::parse('2026-10-16 20:00:00', 'UTC'));
    $expired = $this->getJson('/api/entrance/signing-keys', entranceTestHeaders($plain))->assertStatus(401);
    $unknown = $this->getJson('/api/entrance/signing-keys', entranceTestHeaders(Str::random(48)))->assertStatus(401);

    // A finder of a lost tablet learns nothing from the difference.
    expect($expired->json())->toBe($unknown->json());
});

it('lets a legacy device without an expiry through, and does not stamp last_seen_at on an expired one', function (): void {
    $this->withBrand();
    $legacy = entranceTestLane();
    $expiredPlain = Str::random(48);
    $expired = EntranceDevice::factory()->withToken($expiredPlain)->expired()->create();

    $this->getJson('/api/entrance/signing-keys', entranceTestHeaders($legacy['token']))->assertOk();
    $this->getJson('/api/entrance/signing-keys', entranceTestHeaders($expiredPlain))->assertStatus(401);

    expect($legacy['device']->fresh()->last_seen_at)->not->toBeNull()
        ->and($expired->fresh()->last_seen_at)->toBeNull();
});
