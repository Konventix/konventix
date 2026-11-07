<?php

declare(strict_types=1);

namespace Konventix\Platform\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Konventix\Compliance\Audit\AuditableEvent;
use Konventix\Compliance\Audit\AuditEntry;

/**
 * A file entered a brand's media library through the `UploadMediaItem` Action
 * (the console or the token API). Audited: the API opened uploads to
 * automation (D-V1-03, amended), and a stored file is what a brand serves
 * from its own origin. The entry carries the type and size, not the file name.
 *
 * No actor is passed: Compliance records the ambient one, the person or the
 * API token that uploaded. Raised through `AfterCommit::dispatch()` only.
 */
final class MediaItemUploaded implements AuditableEvent
{
    use Dispatchable;

    public function __construct(
        public readonly string $mediaId,
        public readonly string $brandId,
        public readonly string $mimeType,
        public readonly int $sizeBytes,
    ) {}

    public function auditEntry(): AuditEntry
    {
        return new AuditEntry(
            action: 'platform.media.uploaded',
            subjectId: $this->mediaId,
            brandId: $this->brandId,
            context: ['mime_type' => $this->mimeType, 'size_bytes' => $this->sizeBytes],
        );
    }
}
