<?php

declare(strict_types=1);

namespace Konventix\Sponsoring\Actions;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Konventix\Platform\Media\MediaLibrary;
use Konventix\Sponsoring\Models\Sponsor;
use Konventix\Sponsoring\Support\SponsorReferences;

/**
 * D-SPO-05: a sponsor goes only while nothing shows it — no event's
 * selection, no page block (Task 4.4). Otherwise the answer is "deactivate
 * it", which keeps past events intact (D-SPO-04).
 *
 * The check runs under a lock on the sponsor's row, and `SyncEventSponsors`
 * locks the sponsors it selects: a selection saved at the same moment either
 * lands first and is seen here, or waits and then finds the id gone — it
 * can never be cascaded away unseen by `event_sponsors.sponsor_id`.
 */
final class DeleteSponsor
{
    public function __construct(
        private readonly MediaLibrary $media,
        private readonly SponsorReferences $references,
    ) {}

    public function handle(Sponsor $sponsor): void
    {
        DB::transaction(function () use ($sponsor): void {
            Sponsor::withoutBrandScope()->whereKey($sponsor->getKey())->lockForUpdate()->first();

            if ($this->references->isReferenced($sponsor)) {
                throw ValidationException::withMessages([
                    'sponsor' => __('This sponsor is still chosen for an event or shown in a page block. Deactivate it instead.'),
                ]);
            }

            foreach (array_unique(array_filter([$sponsor->logo_media_id, $sponsor->logo_dark_media_id])) as $mediaId) {
                $this->media->releaseUsage($mediaId, 'sponsoring', 'sponsor', (string) $sponsor->getKey());
            }

            $sponsor->delete();
        });
    }
}
