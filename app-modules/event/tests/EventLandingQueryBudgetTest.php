<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Storage;
use Konventix\Event\Models\Event;
use Konventix\Platform\Models\MediaItem;

/**
 * The query budget of a published event's landing page for a guest (0.24.0
 * spec §7), from a warm per-brand cache: an event with a banner, so the
 * hero's media read is counted, and with whatever every module contributes
 * to the landing page's slots for an event that has nothing else yet.
 */
it('serves an event landing page within its query budget', function (): void {
    Storage::fake('media');
    $brand = $this->withBrand();
    $banner = MediaItem::factory()->create(['brand_id' => $brand->id, 'alt_text' => 'The hall']);
    $event = Event::factory()->published()->create(['banner_media_id' => $banner->id]);

    queryBudgetQueries(fn () => $this->get('/events/'.$event->slug)->assertOk());
    $queries = queryBudgetQueries(fn () => $this->get('/events/'.$event->slug)->assertOk());

    // measured 2026-10-12; lower is fine, higher fails (13 before Task 6; 8 with the brand and operator rows from the cache, 0.24.2 B8, 7 measured).
    // +1 over the local count: the parallel CI suite counts one query more on
    // some runs (main pipelines 2684/2686, not pinned yet, see platform TODO);
    // a failure lists the queries.
    expect(count($queries))->toBeLessThanOrEqual(8, implode("\n", $queries))
        ->and(implode("\n", $queries))->not->toContain('"features"');
});
