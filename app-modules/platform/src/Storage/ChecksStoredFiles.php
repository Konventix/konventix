<?php

declare(strict_types=1);

namespace Konventix\Platform\Storage;

/**
 * Optional companion of {@see StorageMigration} for purposes small enough
 * that `storage:doctor` can afford to look at every file.
 *
 * The doctor's disk check only notices a record whose disk is gone. A file
 * that is gone from a disk that still exists is just as lost, and for
 * uploads that cannot be regenerated (theme fonts) it fails silently — the
 * page falls back to the platform font with no signal. A purpose with an
 * unbounded number of files (the media library) must not implement this:
 * one `exists()` per file would make `helm test` crawl a bucket.
 */
interface ChecksStoredFiles
{
    /**
     * Records whose file is not where the record says it is. Records on a
     * disk that does not resolve are left to the doctor's own disk check.
     *
     * @return iterable<int, StorageRecord>
     */
    public function recordsWithMissingFiles(DiskResolver $disks): iterable;
}
