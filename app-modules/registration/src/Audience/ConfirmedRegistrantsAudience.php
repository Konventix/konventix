<?php

declare(strict_types=1);

namespace Konventix\Registration\Audience;

use Illuminate\Support\LazyCollection;
use Konventix\Messaging\Contracts\RegisteredAudience;
use Konventix\Registration\Enums\RegistrationStatus;
use Konventix\Registration\Models\Registration;

/**
 * Answers Messaging's `RegisteredAudience` from `registrations` (#102):
 * every account holding a confirmed registration for the event on that
 * brand, each once. It mirrors `RegistrationRegistrantAudience` —
 * confirmed only, because a submitted, approved, rejected or cancelled
 * registration is not attendance — narrowed to one event. Stateless.
 *
 * It escapes `BrandScope` and filters with `forBrand()` on the brand it is
 * asked about: the caller is a queued listener with no request behind it,
 * and may run on the operator admin host, where the scope reads an empty
 * table (`.ai/rules/app-modules-src.md`). Account state and membership are
 * Identity's narrowing, not this answer's.
 *
 * A cursor over plain rows: one registrant may hold several registrations
 * for the event, so the ids are made distinct in the query.
 */
final class ConfirmedRegistrantsAudience implements RegisteredAudience
{
    /**
     * @return LazyCollection<int, string>
     */
    public function registeredIdsOf(string $brandId, string $eventId): LazyCollection
    {
        return Registration::withoutBrandScope()
            ->forBrand($brandId)
            ->where('event_id', $eventId)
            ->where('status', RegistrationStatus::Confirmed)
            ->select('registrant_user_id')
            ->distinct()
            ->orderBy('registrant_user_id')
            ->toBase()
            ->cursor()
            ->map(static fn (object $row): string => (string) $row->registrant_user_id);
    }
}
