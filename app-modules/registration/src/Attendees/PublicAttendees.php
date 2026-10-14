<?php

declare(strict_types=1);

namespace Konventix\Registration\Attendees;

use Illuminate\Database\Eloquent\Builder;
use Konventix\Platform\Caching\BrandCache;
use Konventix\Platform\Modules\ModuleGate;
use Konventix\Platform\Users\OpenableProfiles;
use Konventix\Registration\Enums\RegistrationStatus;
use Konventix\Registration\Models\Registrant;
use Konventix\Registration\Models\Registration;

/**
 * The one answer to "who may the public be told is coming" (ADR-0064). The
 * `event.landing` card and the attendees page both read it, so the count on
 * the card and the list behind it cannot drift — the same reason
 * `Offers\PublicOffers` exists.
 *
 * The rule: confirmed registrations only (§4 — `Submitted` and `Approved`
 * are promises, and payment status is deliberately not consulted), one
 * entry per person (§2 — a person with two registrations is one attendee),
 * and a *name* only for a registrant who opted in and whose handle this
 * module has been told (§3, §6). Names are ordered by username so the list
 * says nothing about who registered first.
 *
 * Whether the *event* may show a list at all is `EventSummary`'s question
 * (`showsAttendeeList()`), answered by the caller before this class is
 * asked anything — the same split `PublicOffers` has with the landing
 * page's own visibility rule.
 */
final class PublicAttendees
{
    /** How many names the landing-page card shows before it links on. */
    public const int CARD_NAMES = 12;

    /** Names per page on the attendees page. */
    public const int PAGE_SIZE = 60;

    /**
     * Everyone who counts: confirmed, one per person.
     */
    public static function count(string $eventId): int
    {
        return self::confirmed($eventId)->distinct()->count('registrant_user_id');
    }

    /**
     * `count()` in the event's cache scope for thirty seconds: a volatile
     * number, so it never moves the scope — the short TTL is its freshness.
     *
     * Cast on the way out: Laravel's Redis store keeps a number unserialized
     * and hands it back as a numeric string, so a cache hit is `"30"`, not
     * `30` — the strict return type turned every hit into a TypeError and
     * took the event landing page down until the entry expired (production,
     * 2026-10-14). The array store in tests keeps types, which is why only a
     * Redis-backed instance ever saw it.
     */
    public static function cachedCount(string $brandId, string $eventId): int
    {
        return (int) app(BrandCache::class)->rememberIn($brandId, 'event:'.$eventId, 'attendee-count', static fn (): int => self::count($eventId), 30);
    }

    /**
     * Everyone who may be named, by username.
     *
     * @return Builder<Registrant>
     */
    public static function named(string $eventId): Builder
    {
        return Registrant::query()
            ->whereIn('id', self::confirmed($eventId)->select('registrant_user_id'))
            ->where('listed', true)
            ->whereNotNull('username')
            ->orderBy('username');
    }

    /**
     * ADR-0064 §5: a name links to the person's page only where Community
     * is active for the brand — the same gate the topbar honours. Resolved
     * per call, never cached: `ModuleGate` reads the request's brand.
     */
    public static function profileLinksActive(): bool
    {
        return app(ModuleGate::class)->isActive('community');
    }

    /**
     * Which of these registrants' profile pages the current viewer may open
     * (a link that would 404 is not printed): one batch for the list.
     *
     * @param  iterable<Registrant>  $registrants
     * @return array<string, true>
     */
    public static function openableAmong(iterable $registrants): array
    {
        $ids = [];

        foreach ($registrants as $registrant) {
            $ids[] = (string) $registrant->getKey();
        }

        return OpenableProfiles::among($ids, auth()->user(), self::profileLinksActive());
    }

    /**
     * @return Builder<Registration>
     */
    private static function confirmed(string $eventId): Builder
    {
        return Registration::query()
            ->where('event_id', $eventId)
            ->where('status', RegistrationStatus::Confirmed);
    }
}
