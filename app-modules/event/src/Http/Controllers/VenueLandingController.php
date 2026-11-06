<?php

declare(strict_types=1);

namespace Konventix\Event\Http\Controllers;

use Inertia\Inertia;
use Inertia\Response;
use Konventix\Event\Data\VenueAccessPlaceData;
use Konventix\Event\Data\VenueImageData;
use Konventix\Event\Data\VenuePageData;
use Konventix\Event\Models\Venue;
use Konventix\Platform\Media\MediaLibrary;

/**
 * The public venue page (SPEC.md "Owns" — Venue): pictures, description,
 * how to get there, where to park, where to unload, and the opening times
 * of the site, on the brand's own domain.
 *
 * A venue has no visibility of its own. It is public exactly while one of
 * the events assigned to it is (`Venue::isPubliclyReachable()`), so a venue
 * an operator keeps for next year stays a console record and this route
 * 404s — the same answer `EventLandingController::show()` gives a draft
 * event.
 *
 * Every section is optional. An attribute nobody filled in is absent from
 * the props rather than empty, and the page renders no heading for it.
 */
final class VenueLandingController
{
    public function show(Venue $venue, MediaLibrary $media): Response
    {
        abort_unless($venue->isPubliclyReachable(), 404);

        return Inertia::render('event/Venue', [
            'venue' => VenuePageData::ofVenue($venue),
            'images' => $this->images($venue, $media),
            'openingTimes' => $venue->opening_times->all(),
            'parkingSpots' => VenueAccessPlaceData::ofPlaces($venue->parking_spots),
            'loadingZones' => VenueAccessPlaceData::ofPlaces($venue->loading_zones),
        ]);
    }

    /**
     * The pictures in the order the page shows them — the primary first —
     * resolved through the library, which answers null for one that has
     * since been deleted (ADR-0035). A stale reference is skipped, so the
     * carousel never holds a broken image.
     *
     * @return list<VenueImageData>
     */
    private function images(Venue $venue, MediaLibrary $media): array
    {
        $images = [];

        $mediaIds = $venue->orderedImageMediaIds();
        $references = $media->referencesFor($mediaIds);

        foreach ($mediaIds as $mediaId) {
            $reference = $references[$mediaId] ?? null;

            if ($reference === null) {
                continue;
            }

            $images[] = new VenueImageData($reference['url'], $reference['altText']);
        }

        return $images;
    }
}
