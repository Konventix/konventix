<?php

declare(strict_types=1);

namespace Konventix\Registration\Audience;

use Konventix\Platform\Audience\EventAudienceContributor;
use Konventix\Registration\Enums\RegistrationStatus;
use Konventix\Registration\Models\Registration;

/**
 * Registration's part of D-AUD-01: a confirmed registration for the event.
 * Confirmed only, the `RegistrationRegistrantAudience` rule. Escapes the
 * scope and filters on the ids it is given — the caller may be a console
 * request or a queued job.
 */
final class RegistrationEventAudience implements EventAudienceContributor
{
    public function includes(string $userId, string $eventId): bool
    {
        return Registration::withoutBrandScope()
            ->where('event_id', $eventId)
            ->where('registrant_user_id', $userId)
            ->where('status', RegistrationStatus::Confirmed)
            ->exists();
    }

    public function eventIdsFor(string $userId, string $brandId): array
    {
        return array_values(Registration::withoutBrandScope()
            ->forBrand($brandId)
            ->where('registrant_user_id', $userId)
            ->where('status', RegistrationStatus::Confirmed)
            ->distinct()
            ->pluck('event_id')
            ->map(static fn (mixed $id): string => (string) $id)
            ->all());
    }

    public function userIdsFor(string $eventId): array
    {
        return array_values(Registration::withoutBrandScope()
            ->where('event_id', $eventId)
            ->whereNotNull('registrant_user_id')
            ->where('status', RegistrationStatus::Confirmed)
            ->distinct()
            ->pluck('registrant_user_id')
            ->map(static fn (mixed $id): string => (string) $id)
            ->all());
    }
}
