<?php

declare(strict_types=1);

namespace Konventix\Platform\Audience;

/**
 * "Event users" as one Platform contract (D-AUD-01, ADR-0076): true for a
 * valid registration, a ticket or admission, or an accepted or completed shift. With no contributor
 * bound the answer is false — fail closed, the `RegistrantAudience` rule.
 *
 * Bound `scoped()`: the memo is per request and must not outlive it on an
 * Octane worker (`.ai/rules/providers.md`).
 */
final class EventAudience
{
    public const string TAG = 'konventix.event-audience';

    /** @var array<string, bool> */
    private array $includes = [];

    /** @var array<string, list<string>> */
    private array $eventIds = [];

    /**
     * @param  iterable<EventAudienceContributor>  $contributors
     */
    public function __construct(private readonly iterable $contributors) {}

    public function includes(string $userId, string $eventId): bool
    {
        return $this->includes[$userId.':'.$eventId] ??= $this->ask($userId, $eventId);
    }

    /**
     * @return list<string>
     */
    public function eventIdsFor(string $userId, string $brandId): array
    {
        $key = $userId.':'.$brandId;

        if (isset($this->eventIds[$key])) {
            return $this->eventIds[$key];
        }

        $ids = [];

        foreach ($this->contributors as $contributor) {
            array_push($ids, ...$contributor->eventIdsFor($userId, $brandId));
        }

        $ids = array_values(array_unique($ids));
        sort($ids);

        return $this->eventIds[$key] = $ids;
    }

    private function ask(string $userId, string $eventId): bool
    {
        foreach ($this->contributors as $contributor) {
            if ($contributor->includes($userId, $eventId)) {
                return true;
            }
        }

        return false;
    }
}
