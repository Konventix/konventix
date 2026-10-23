<?php

declare(strict_types=1);

namespace Konventix\Resources\Support;

use Illuminate\Contracts\Auth\Authenticatable;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Modules\ModuleGate;
use Konventix\Platform\Users\OpenableProfiles;
use Konventix\Resources\Models\SeatPerson;

/**
 * The profile links of the handles on a public seat plan's card, for one
 * signed-in viewer (D-RES-18, ADR-0093).
 *
 * The cached occupancy is shared by everybody, so its `profileUrl` is the
 * guest's (ADR-0089 §3). A member who may open more profiles than a guest —
 * `internal`, or `event` for someone who shares an event (ADR-0052) — gets the
 * rest of them from here, resolved the way the attendee list resolves its own:
 * `OpenableProfiles::among($ids, $viewer, …)`, one batch whatever the number
 * of handles. A profile hidden by moderation is never openable
 * (`CommunityProfileLinks`).
 *
 * **It answers only for handles the plan's cached occupancy already names.**
 * The handles are read from that very entry (`PublicSeatplanReader`), not from
 * the request, and a handle that is not in it is left out of the answer — not
 * marked "no link" — so the endpoint cannot be used to ask whether anybody is
 * an openable profile, or has opted in, or sits anywhere. It reveals no one the
 * public payload does not already name.
 *
 * Handles map to accounts through `resource_seat_people` and only for people
 * who still share (`shows_seat_publicly`, not erased) — the rule the occupancy
 * used to print the name. A handle two rows claim at once (a rename in flight)
 * is ambiguous and gets no link rather than the wrong person's.
 */
final class PublicSeatProfileLinks
{
    public function __construct(
        private readonly PublicSeatplanReader $plans,
        private readonly BrandContext $brands,
        private readonly ModuleGate $gate,
    ) {}

    /**
     * Null for a plan that is not open to the public (unknown, unpublished,
     * its event unlisted, another brand's): the same refusal as the plan
     * answers, so the endpoint is no way to ask which plans exist.
     *
     * @param  list<string>  $handles
     * @return array<string, string|null> profile address by handle, null where the viewer may not open it
     */
    public function forViewer(string $eventId, string $planId, array $handles, ?Authenticatable $viewer): ?array
    {
        $entry = $this->plans->occupancyBody($eventId, $planId);
        $brand = $this->brands->current();

        if ($entry === null || $brand === null) {
            return null;
        }

        $asked = array_values(array_intersect(array_unique($handles), $this->handlesNamedBy($entry['body'])));

        if ($asked === []) {
            return [];
        }

        /** @var array<string, list<string>> $accounts user ids by handle */
        $accounts = [];

        foreach (SeatPerson::query()
            ->whereIn('username', $asked)
            ->where('shows_seat_publicly', true)
            ->whereNull('anonymized_at')
            ->get(['user_id', 'username']) as $person) {
            $accounts[(string) $person->username][] = (string) $person->user_id;
        }

        $unambiguous = array_filter($accounts, static fn (array $ids): bool => count($ids) === 1);

        $openable = OpenableProfiles::among(
            array_map(static fn (array $ids): string => $ids[0], array_values($unambiguous)),
            $viewer,
            $this->gate->isActiveForBrand('community', (string) $brand->getKey()),
        );

        $links = [];

        foreach ($asked as $handle) {
            $userId = isset($unambiguous[$handle]) ? $unambiguous[$handle][0] : null;

            $links[$handle] = $userId !== null && isset($openable[$userId])
                ? PublicSeatNames::profilePath($handle)
                : null;
        }

        return $links;
    }

    /**
     * The handles the cached occupancy prints, whichever place they sit on.
     *
     * @return list<string>
     */
    private function handlesNamedBy(string $occupancyBody): array
    {
        $occupancy = json_decode($occupancyBody, true, 512, JSON_THROW_ON_ERROR);
        $names = is_array($occupancy) && is_array($occupancy['names'] ?? null) ? $occupancy['names'] : [];
        $handles = [];

        foreach ($names as $name) {
            if (is_array($name) && is_string($name['username'] ?? null)) {
                $handles[] = $name['username'];
            }
        }

        return array_values(array_unique($handles));
    }
}
