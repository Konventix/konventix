<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Konventix\Admission\Audience\AdmissionHolderAudience;
use Konventix\Admission\Enums\AdmissionState;
use Konventix\Admission\Models\Admission;
use Konventix\Messaging\Contracts\AdmittedAudience;
use Konventix\Platform\Models\Brand;

/**
 * Admission binds Messaging's `AdmittedAudience` (#102): every account that
 * holds an assigned admission for one event of one brand, each once — not a
 * check-in state. Account state and membership are Identity's narrowing,
 * not this answer's. `admittedAudience*` helper names are scoped to this
 * file (.ai/rules/tests.md).
 *
 * @return list<string>
 */
function admittedAudienceOf(string $brandId, string $eventId): array
{
    $ids = [];

    foreach (app(AdmittedAudience::class)->admittedIdsOf($brandId, $eventId) as $id) {
        $ids[] = $id;
    }

    return $ids;
}

it('binds the AdmittedAudience contract to its own implementation', function (): void {
    expect(app(AdmittedAudience::class))->toBeInstanceOf(AdmissionHolderAudience::class);
});

it('answers the assigned holders of one event, each once', function (): void {
    $brand = $this->withBrand();

    $eventX = (string) Str::ulid();
    $eventY = (string) Str::ulid();

    [$h1, $h2, $h3, $h4, $h5] = array_map(
        static fn (): string => (string) Str::ulid(),
        range(1, 5),
    );

    Admission::factory()->count(2)->assigned($h1)->create(['event_id' => $eventX]);
    Admission::factory()->role('crew')->assigned($h2)->create(['event_id' => $eventX]);
    Admission::factory()->create(['event_id' => $eventX]);
    $revoked = Admission::factory()->assigned($h3)->revoked()->create(['event_id' => $eventX]);
    Admission::factory()->assigned($h4)->create(['event_id' => $eventY]);

    $this->withBrand(Brand::factory()->create());
    Admission::factory()->assigned($h5)->create(['event_id' => $eventX]);
    $this->withBrand($brand);

    // The revoked admission keeps its holder — the state alone leaves it out.
    expect($revoked->state)->toBe(AdmissionState::Revoked)
        ->and($revoked->holder_user_id)->toBe($h3);

    // H1 once despite two admissions, H2 (crew counts); the issued admission
    // has no holder, H3's is revoked, H4 is another event, H5 another brand.
    $expected = [$h1, $h2];
    sort($expected);

    expect(admittedAudienceOf($brand->getKey(), $eventX))->toBe($expected);
});
