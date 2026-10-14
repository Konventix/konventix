<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Caching\BrandCache;
use Konventix\Registration\Attendees\PublicAttendees;

/**
 * A cache hit on the attendee count is an int even when the store hands the
 * number back as a string, as Laravel's Redis store does (production
 * 2026-10-14: every hit was a TypeError on the event landing page). The test
 * seeds the entry with the string a Redis hit returns, because the array
 * store used here would otherwise keep the int.
 */
it('returns the cached attendee count as an int when the store hands back a numeric string', function (): void {
    $this->withBrand();
    $brandId = (string) app(BrandContext::class)->id();
    $eventId = (string) Str::ulid();

    app(BrandCache::class)->rememberIn($brandId, 'event:'.$eventId, 'attendee-count', static fn (): string => '30', 30);

    expect(PublicAttendees::cachedCount($brandId, $eventId))->toBe(30);
});
