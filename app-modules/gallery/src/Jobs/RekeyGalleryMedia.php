<?php

declare(strict_types=1);

namespace Konventix\Gallery\Jobs;

use DateTimeInterface;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Konventix\Gallery\Models\Gallery;
use Konventix\Gallery\Models\GalleryImage;
use Konventix\Platform\Media\ProtectedMedia;

/**
 * D-GAL-06: every image behind the gallery's epoch moves to fresh keys and
 * catches up. Idempotent per image — a retry skips what moved.
 *
 * One run handles a bounded slice — `$batch` images or `BUDGET_SECONDS`,
 * whichever ends first — and queues the next run while images remain behind
 * the epoch. On object storage a rekey is several copies and a delete per
 * image, so a gallery of thousands could never finish inside the worker's
 * 60-second timeout in one run; a slice always does, and the console's
 * "moving" state (`Gallery::isMoving()`) clears with the last one. The
 * follow-up is checked against the gallery's current epoch, so a visibility
 * change during a run is picked up too.
 *
 * Two runs for one gallery never overlap (`WithoutOverlapping`, a cache
 * lock): two rekeys of one image at once could leave its row on keys the
 * other run already deleted. A duplicate — a move and a visibility change
 * in quick succession — is released and, when it runs, finds what is left.
 * Retries are bounded by time (`retryUntil()`), since every release by the
 * lock counts as an attempt; `$maxExceptions` still stops a run that keeps
 * throwing. The lock expires after one attempt's lifetime, so a run killed
 * by the timeout does not hold it.
 */
final class RekeyGalleryMedia implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    /**
     * Seconds of work per run before the rest is handed to the next one;
     * well inside supervisor-1's 60-second timeout even when the last
     * image of the slice is slow.
     */
    public const int BUDGET_SECONDS = 40;

    public int $maxExceptions = 3;

    public int $timeout = 60;

    /**
     * @param  int  $chunk  rows per page; paging is by id because each
     *                      handled row leaves the epoch filter
     * @param  int  $batch  images per run at most
     */
    public function __construct(public readonly string $galleryId, public readonly int $chunk = 100, public readonly int $batch = 100) {}

    public function retryUntil(): DateTimeInterface
    {
        return now()->addMinutes(30);
    }

    /**
     * @return list<WithoutOverlapping>
     */
    public function middleware(): array
    {
        return [(new WithoutOverlapping('gallery-rekey:'.$this->galleryId))->releaseAfter(10)->expireAfter(90)];
    }

    public function handle(ProtectedMedia $media): void
    {
        $gallery = Gallery::withoutBrandScope()->find($this->galleryId);

        if ($gallery === null) {
            return;
        }

        $started = hrtime(true);
        $handled = 0;
        $behind = static fn () => GalleryImage::withoutBrandScope()
            ->where('gallery_id', $gallery->id)
            ->where('storage_epoch', '<', $gallery->storage_epoch);

        foreach ($behind()->lazyById(min($this->chunk, $this->batch)) as $image) {
            $media->rekey($image->media_item_id);
            $image->forceFill(['storage_epoch' => $gallery->storage_epoch])->save();
            $handled++;

            if ($handled >= $this->batch || (hrtime(true) - $started) / 1e9 >= self::BUDGET_SECONDS) {
                break;
            }
        }

        $current = Gallery::withoutBrandScope()->whereKey($gallery->id)->value('storage_epoch');
        $remaining = GalleryImage::withoutBrandScope()->where('gallery_id', $gallery->id)->where('storage_epoch', '<', $current)->exists();

        // A moment's delay lets this run end and free the lock first.
        if ($remaining) {
            self::dispatch($this->galleryId, $this->chunk, $this->batch)->delay(now()->addSecond());
        }
    }
}
