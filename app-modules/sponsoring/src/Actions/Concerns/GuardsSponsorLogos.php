<?php

declare(strict_types=1);

namespace Konventix\Sponsoring\Actions\Concerns;

use Illuminate\Validation\ValidationException;
use Konventix\Platform\Media\MediaLibrary;
use Konventix\Sponsoring\Data\SponsorInput;
use Konventix\Sponsoring\Models\Sponsor;

/**
 * D-SPO-02 for both write Actions: each logo is an image of this brand's
 * library and landscape (width > height), measured from the stored original
 * through Platform's doorway (`MediaLibrary`, ADR-0035); and the library is
 * told which files the sponsor wears, so it refuses to delete them.
 *
 * The using class holds `private readonly MediaLibrary $media`.
 *
 * @property-read MediaLibrary $media
 */
trait GuardsSponsorLogos
{
    /**
     * A logo the sponsor already wears is not measured again: it passed when
     * it was chosen, and a sponsor must stay editable even when its file
     * predates this rule or can no longer be read.
     */
    private function guardLogos(string $brandId, SponsorInput $input, ?Sponsor $current = null): void
    {
        $worn = $current === null ? [] : $this->logosOf($current);

        foreach (['logoMediaId' => $input->logoMediaId, 'logoDarkMediaId' => $input->logoDarkMediaId] as $field => $mediaId) {
            if ($mediaId === null || in_array($mediaId, $worn, true)) {
                continue;
            }

            if (! $this->media->belongsToBrand($mediaId, $brandId)) {
                throw ValidationException::withMessages([$field => __('This file belongs to a different brand.')]);
            }

            // What the library's picker (and the token API's media list) offers:
            // a gallery or protected image of the brand is not a library picture.
            $size = $this->media->isLibraryImageOf($mediaId, $brandId) ? $this->media->dimensionsOf($mediaId) : null;

            if ($size === null) {
                throw ValidationException::withMessages([$field => __('A logo must be an image.')]);
            }

            if ($size['width'] <= $size['height']) {
                throw ValidationException::withMessages([$field => __('A logo must be wider than it is tall.')]);
            }
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function attributes(SponsorInput $input): array
    {
        $description = $input->description === null ? null : trim($input->description);

        return [
            'name' => trim($input->name),
            'url' => $input->url,
            'logo_media_id' => $input->logoMediaId,
            'logo_dark_media_id' => $input->logoDarkMediaId,
            'description' => $description === '' ? null : $description,
            'active' => $input->active,
        ];
    }

    /**
     * The files a sponsor wears, each once — one file may serve as both
     * logos, and a usage is per file (the `UpdateBrand` rule).
     *
     * @return list<string>
     */
    private function logosOf(Sponsor $sponsor): array
    {
        return array_values(array_unique(array_filter(
            [$sponsor->logo_media_id, $sponsor->logo_dark_media_id],
            static fn (?string $id): bool => $id !== null,
        )));
    }

    /**
     * Diffed as sets, like `UpdateBrand::syncMarkUsages()`.
     *
     * @param  list<string>  $before
     */
    private function syncLogoUsages(Sponsor $sponsor, array $before): void
    {
        $after = $this->logosOf($sponsor);

        foreach (array_diff($before, $after) as $released) {
            $this->media->releaseUsage($released, 'sponsoring', 'sponsor', (string) $sponsor->getKey());
        }

        foreach (array_diff($after, $before) as $worn) {
            $this->media->recordUsage($worn, 'sponsoring', 'sponsor', (string) $sponsor->getKey());
        }
    }
}
