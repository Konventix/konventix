<?php

declare(strict_types=1);

namespace Konventix\Resources\Console;

use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Collection;
use Konventix\Resources\Events\StationChanged;
use Konventix\Resources\Models\Station;

/**
 * Announces every live station again as `StationChanged` (ADR-0086): the
 * backfill for a consumer that was installed after the stations were drawn
 * (Commerce's pickup point, D-COM-25), the same shape as
 * `resources:replay-seats`. The event carries the station's current state,
 * `published` taken from the row, so a replay is a no-op for a consumer that
 * is already current — it upserts by `stationId`.
 *
 * Removed stations are not announced: a consumer that never heard of one has
 * nothing to forget.
 */
final class ReplayStationsCommand extends Command
{
    protected $signature = 'resources:replay-stations
        {--event= : Limit to one event by ULID instead of every station}
        {--chunk=200 : Rows per database round trip}';

    protected $description = 'Re-announce stations so other modules rebuild their pickup-point read models';

    public function handle(): int
    {
        $only = $this->option('event');
        $only = is_string($only) && $only !== '' ? $only : null;
        $chunk = max(1, (int) $this->option('chunk'));

        $query = Station::withoutBrandScope();

        if ($only !== null) {
            $query->where('event_id', $only);
        }

        $replayed = 0;

        $query->orderBy('id')->chunkById($chunk, function (Collection $stations) use (&$replayed): void {
            /** @var Station $station */
            foreach ($stations as $station) {
                event(new StationChanged(
                    stationId: $station->id,
                    planId: $station->plan_id,
                    eventId: $station->event_id,
                    brandId: $station->brand_id,
                    name: $station->name,
                    type: $station->type->value,
                    active: $station->active,
                    published: $station->is_published,
                    removed: false,
                ));

                $replayed++;
            }
        });

        $this->info("Re-announced {$replayed} station(s).");

        return self::SUCCESS;
    }
}
