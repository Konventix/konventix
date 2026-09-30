<?php

declare(strict_types=1);

namespace Konventix\Admission\Support;

use Konventix\Admission\Models\Admission;

/**
 * Turns what a device claims about its operator into what is stored (D-ENT-02).
 *
 * A device is trusted to say who is at the tag, but not to name anybody: a
 * `user_id` is kept only when that user holds — or held — a crew admission
 * for this event (revoked badges count, so a scan made before the revocation
 * stays attributed). Otherwise the whole claim is dropped, label included;
 * the scan itself is unaffected. A crew member is stored as the id alone, no
 * name; free text is trimmed and cut to 60 characters.
 *
 * One instance per batch: it remembers each user id it has already looked up.
 */
final class OperatorAttribution
{
    public const int LABEL_MAX = 60;

    /** @var array<string, bool> */
    private array $crew = [];

    /**
     * @return array{user_id: string|null, label: string|null}
     */
    public function resolve(string $brandId, string $eventId, ?string $userId, ?string $label): array
    {
        if ($userId !== null && $userId !== '') {
            return $this->isCrew($brandId, $eventId, $userId)
                ? ['user_id' => $userId, 'label' => null]
                : ['user_id' => null, 'label' => null];
        }

        $label = $label === null ? '' : mb_substr(trim($label), 0, self::LABEL_MAX);

        return ['user_id' => null, 'label' => $label === '' ? null : $label];
    }

    private function isCrew(string $brandId, string $eventId, string $userId): bool
    {
        return $this->crew[$brandId.$eventId.$userId] ??= Admission::withoutBrandScope()
            ->where('brand_id', $brandId)
            ->where('event_id', $eventId)
            ->whereNotNull('assignment_id')
            ->where('holder_user_id', $userId)
            ->exists();
    }
}
