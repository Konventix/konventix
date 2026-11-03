<?php

declare(strict_types=1);

namespace Konventix\Platform\Media;

/**
 * One module's answer to "does a row of mine still carry this protected
 * upload?" (#426). A module that keeps a media ULID in a column of its own
 * instead of a `MediaUsage` row (Competition's proofs) implements this and
 * tags it with {@see self::TAG}; `PruneUnattachedUploads` asks every tagged
 * implementation before it deletes an upload nobody has a `MediaUsage` for.
 * Platform knows no module table (ADR-0004), the direction `SponsorUsageCounter`
 * set.
 *
 * Answer `true` whenever in doubt: a kept orphan costs a few kilobytes, a
 * deleted proof cannot be brought back. Runs on any host: escape `BrandScope`
 * and pin the brand you are given.
 */
interface UploadReferences
{
    public const string TAG = 'konventix.upload-references';

    public function isReferenced(string $mediaId, string $brandId): bool;
}
