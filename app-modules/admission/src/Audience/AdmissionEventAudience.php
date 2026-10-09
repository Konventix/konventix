<?php

declare(strict_types=1);

namespace Konventix\Admission\Audience;

use Konventix\Admission\Enums\AdmissionState;
use Konventix\Admission\Models\Admission;
use Konventix\Platform\Audience\EventAudienceContributor;

/**
 * Admission's part of D-AUD-01: a held ticket — an admission naming this
 * person as holder that is neither revoked nor expired (ADR-0061: the ticket
 * is the admission's rendering). Escapes the scope and filters on the ids it
 * is given — the caller may be a console request or a queued job.
 */
final class AdmissionEventAudience implements EventAudienceContributor
{
    public function includes(string $userId, string $eventId): bool
    {
        return Admission::withoutBrandScope()
            ->where('event_id', $eventId)
            ->where('holder_user_id', $userId)
            ->whereIn('state', [AdmissionState::Issued, AdmissionState::Assigned])
            ->exists();
    }

    public function eventIdsFor(string $userId, string $brandId): array
    {
        return array_values(Admission::withoutBrandScope()
            ->forBrand($brandId)
            ->where('holder_user_id', $userId)
            ->whereIn('state', [AdmissionState::Issued, AdmissionState::Assigned])
            ->distinct()
            ->pluck('event_id')
            ->map(static fn (mixed $id): string => (string) $id)
            ->all());
    }

    public function userIdsFor(string $eventId): array
    {
        return array_values(Admission::withoutBrandScope()
            ->where('event_id', $eventId)
            ->whereNotNull('holder_user_id')
            ->whereIn('state', [AdmissionState::Issued, AdmissionState::Assigned])
            ->distinct()
            ->pluck('holder_user_id')
            ->map(static fn (mixed $id): string => (string) $id)
            ->all());
    }
}
