<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Konventix\Messaging\Contracts\RegisteredAudience;
use Konventix\Platform\Models\Brand;
use Konventix\Registration\Audience\ConfirmedRegistrantsAudience;
use Konventix\Registration\Models\Registration;
use Konventix\Registration\Models\RegistrationType;

/**
 * Registration binds Messaging's `RegisteredAudience` (#102): the accounts
 * holding a confirmed registration for one event of one brand, each once.
 * Account state and membership are not this answer's concern — Messaging
 * narrows through Identity's `BrandAudience::activeMembersAmong()`.
 * `registeredAudience*` helper names are scoped to this file
 * (.ai/rules/tests.md).
 *
 * @return list<string>
 */
function registeredAudienceOf(string $brandId, string $eventId): array
{
    $ids = [];

    foreach (app(RegisteredAudience::class)->registeredIdsOf($brandId, $eventId) as $id) {
        $ids[] = $id;
    }

    return $ids;
}

it('binds the RegisteredAudience contract to its own implementation', function (): void {
    expect(app(RegisteredAudience::class))->toBeInstanceOf(ConfirmedRegistrantsAudience::class);
});

it('answers the confirmed registrants of one event, each once', function (): void {
    $brand = $this->withBrand();

    $eventX = (string) Str::ulid();
    $eventY = (string) Str::ulid();
    $typeX = RegistrationType::factory()->forEvent($eventX)->create();
    $typeY = RegistrationType::factory()->forEvent($eventY)->create();

    [$r1, $r2, $r3, $r4, $r5, $r6, $r7] = array_map(
        static fn (): string => (string) Str::ulid(),
        range(1, 7),
    );

    Registration::factory()->forType($typeX)->forRegistrant($r1)->confirmed()->create();
    Registration::factory()->forType($typeX)->forRegistrant($r1)->confirmed()->create();
    Registration::factory()->forType($typeX)->forRegistrant($r2)->confirmed()->create();
    Registration::factory()->forType($typeX)->forRegistrant($r3)->create();
    Registration::factory()->forType($typeX)->forRegistrant($r4)->approved()->create();
    Registration::factory()->forType($typeX)->forRegistrant($r5)->cancelled()->create();
    Registration::factory()->forType($typeY)->forRegistrant($r6)->confirmed()->create();

    // Another brand with a registration type on the same event ULID.
    $this->withBrand(Brand::factory()->create());
    $typeXElsewhere = RegistrationType::factory()->forEvent($eventX)->create();
    Registration::factory()->forType($typeXElsewhere)->forRegistrant($r7)->confirmed()->create();
    $this->withBrand($brand);

    // R1 once despite two confirmed rows, R2; R3 submitted, R4 approved and
    // R5 cancelled are not confirmed, R6 is another event, R7 another brand.
    $expected = [$r1, $r2];
    sort($expected);

    expect(registeredAudienceOf($brand->getKey(), $eventX))->toBe($expected);
});
