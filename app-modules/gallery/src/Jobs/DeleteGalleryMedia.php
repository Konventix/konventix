<?php

declare(strict_types=1);

namespace Konventix\Gallery\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Konventix\Platform\Media\ProtectedMedia;

/**
 * Deletes the files and media rows of removed gallery images, a bounded
 * slice per job. Removing images (or a whole gallery) deletes their rows in
 * one transaction and queues these after commit with the media ids captured
 * before: a request that dies part-way can no longer leave originals — EXIF
 * and GPS included — on the disk under rows nobody can see or clean up.
 * Idempotent: `ProtectedMedia::delete()` deletes the files before the row
 * and skips an id that is already gone, so a retry finishes the slice.
 */
final class DeleteGalleryMedia implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    /** Media items per job: a handful of storage deletes, well inside the worker timeout. */
    public const int BATCH = 50;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [10, 60];

    /**
     * @param  list<string>  $mediaIds
     */
    public function __construct(public readonly array $mediaIds) {}

    /**
     * Queue the deletes for `$mediaIds` in slices, each after the caller's
     * transaction commits.
     *
     * @param  list<string>  $mediaIds
     */
    public static function queueFor(array $mediaIds): void
    {
        foreach (array_chunk($mediaIds, self::BATCH) as $slice) {
            self::dispatch($slice)->afterCommit();
        }
    }

    public function handle(ProtectedMedia $media): void
    {
        foreach ($this->mediaIds as $mediaId) {
            $media->delete($mediaId);
        }
    }
}
