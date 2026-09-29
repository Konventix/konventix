<?php

declare(strict_types=1);

namespace Konventix\Agenda\Console;

use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Collection;
use Konventix\Agenda\Enums\ItemState;
use Konventix\Agenda\Events\AgendaItemAnnounced;
use Konventix\Agenda\Models\AgendaItem;

/**
 * Restates every programme item for downstream read models (competition
 * board design §8.2), on the `competition:announce-competitions` pattern.
 * Safe to re-run; post-rollout step of #364 (docs/operations.md).
 */
final class AnnounceItemsCommand extends Command
{
    protected $signature = 'agenda:announce-items {--chunk=500 : Items per database round trip}';

    protected $description = 'Re-emit AgendaItemAnnounced for every programme item so downstream read models can be backfilled';

    public function handle(): int
    {
        $chunk = max(1, (int) $this->option('chunk'));
        $announced = 0;

        AgendaItem::withoutBrandScope()
            ->orderBy('id')
            ->chunkById($chunk, function (Collection $items) use (&$announced): void {
                foreach ($items as $item) {
                    event(new AgendaItemAnnounced(
                        agendaItemId: $item->id,
                        eventId: $item->event_id,
                        brandId: $item->brand_id,
                        title: $item->title,
                        startsAt: $item->starts_at?->toIso8601String(),
                        endsAt: $item->ends_at?->toIso8601String(),
                        competitionPause: $item->competition_pause?->value,
                        competitionPauseFactor: $item->competitionPauseFactor(),
                        published: $item->state === ItemState::Published,
                    ));

                    $announced++;
                }
            });

        $this->components->info("Announced {$announced} programme item(s).");

        return self::SUCCESS;
    }
}
