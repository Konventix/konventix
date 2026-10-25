<?php

declare(strict_types=1);

namespace Database\Seeders\Demo\Showcase\Floor;

use Database\Seeders\Demo\Showcase\ShowcaseEvent;
use Konventix\Resources\Enums\BookingState;
use Konventix\Resources\Models\Resource;
use Konventix\Resources\Models\ResourceBooking;
use Konventix\Resources\Models\ResourceClaim;
use Konventix\Resources\Support\EligiblePlaces;

/**
 * The free places single tickets pick from, in a fixed scattered order per
 * event, so a re-seed looks the same and the hall does not fill block by
 * block: eligible for the claim (Resources' own rule, `EligiblePlaces`), not
 * occupied, not the Orga-Tisch, and accessible places only for the
 * organisers' placements.
 */
final class ShowcaseSeatPool
{
    /** @var array<string, list<string>> free place ids per category set */
    private array $free = [];

    /** @var array<string, list<string>> */
    private array $accessible = [];

    /** @var array<string, true> */
    private array $taken = [];

    public function __construct(private readonly ShowcaseEvent $event) {}

    /**
     * @return list<string>
     */
    public function take(ResourceClaim $claim, int $count): array
    {
        return $this->from($this->free, $claim, $count);
    }

    /**
     * @return list<string>
     */
    public function takeAccessible(ResourceClaim $claim, int $count): array
    {
        return $this->from($this->accessible, $claim, $count);
    }

    /**
     * @param  array<string, list<string>>  $lists
     * @return list<string>
     */
    private function from(array &$lists, ResourceClaim $claim, int $count): array
    {
        $key = $this->load($claim);
        $chosen = [];

        while (count($chosen) < $count && ($lists[$key] ?? []) !== []) {
            $id = array_shift($lists[$key]);

            if (! isset($this->taken[$id])) {
                $this->taken[$id] = true;
                $chosen[] = $id;
            }
        }

        return $chosen;
    }

    private function load(ResourceClaim $claim): string
    {
        $types = $claim->resource_type_ids;
        sort($types);
        $key = implode(',', $types);

        if (isset($this->free[$key])) {
            return $key;
        }

        $eligible = app(EligiblePlaces::class)->forClaim($claim);
        $occupied = ResourceBooking::query()
            ->whereIn('resource_id', $eligible->keys()->all())
            ->whereIn('state', BookingState::occupyingValues())
            ->pluck('resource_id')
            ->flip();
        $slug = $this->event->event->slug;
        $open = $eligible
            ->reject(fn (Resource $place): bool => $occupied->has($place->getKey()) || in_array($place->ref, Saalplan::ORGA_TABLE_REFS, true))
            ->sortBy(fn (Resource $place): int => crc32($slug.'/'.$place->ref))
            ->values();

        $this->free[$key] = array_values($open->reject(fn (Resource $place): bool => $place->accessible)->map(fn (Resource $place): string => (string) $place->getKey())->all());
        $this->accessible[$key] = array_values($open->filter(fn (Resource $place): bool => $place->accessible)->sortBy('ref')->map(fn (Resource $place): string => (string) $place->getKey())->all());

        return $key;
    }
}
