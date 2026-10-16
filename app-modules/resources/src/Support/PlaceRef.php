<?php

declare(strict_types=1);

namespace Konventix\Resources\Support;

use Konventix\Resources\Models\Resource;

/**
 * The human key of a place for an error text: its ref, else its label, else
 * the id when the row is gone or belongs to another brand.
 *
 * Brand-filtered (2026-09-10 fix wave, #278): a registrant reaches this by
 * posting a place id, and an id of another brand must not hand that brand's
 * ref back in the text.
 */
final class PlaceRef
{
    public static function of(string $placeId, string $brandId): string
    {
        $place = Resource::withoutBrandScope()->whereKey($placeId)->where('brand_id', $brandId)->first();

        // An explicit null check, not `$place?->ref`: Larastan mistypes
        // `Builder::first()` here as never-null (`nullsafe.neverNull`).
        return $place !== null ? ($place->ref ?? $place->label ?? $placeId) : $placeId;
    }
}
