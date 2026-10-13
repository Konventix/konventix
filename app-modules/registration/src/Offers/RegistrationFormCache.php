<?php

declare(strict_types=1);

namespace Konventix\Registration\Offers;

use Konventix\Platform\Caching\BrandCache;

/**
 * Names the scope the registration form cache lives in and moves it
 * (0.24.2 A4): one scope per event. Model writes bump it through
 * `InvalidateShopOffers`; the entry-condition pivot (`sync()` fires no model
 * event) bumps it by hand.
 */
final class RegistrationFormCache
{
    public static function scopeFor(string $eventId): string
    {
        return 'event:'.$eventId;
    }

    /** After the outermost commit. */
    public static function forgetEvent(string $brandId, string $eventId): void
    {
        app(BrandCache::class)->bumpScopeAfterCommit($brandId, self::scopeFor($eventId));
    }
}
