<?php

declare(strict_types=1);

namespace Konventix\Event\Data;

use Konventix\Event\Models\Venue;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One venue on the event landing page: it links to its own public page and
 * wears its primary picture (Task 18).
 */
#[TypeScript]
final class PublicEventVenueData extends Data
{
    public function __construct(
        /** Links to the venue's own public page. */
        public readonly string $slug,
        public readonly string $name,
        public readonly string $addressLine1,
        public readonly string $postalCode,
        public readonly string $city,
        public readonly bool $isPrimary,
        /** The venue's primary picture, null when it has none. */
        public readonly ?string $imageUrl,
        public readonly ?string $imageAlt,
    ) {}

    /**
     * @param  array{url: string, altText?: string|null}|null  $picture
     */
    public static function forVenue(Venue $venue, ?array $picture): self
    {
        return new self(
            slug: $venue->slug,
            name: $venue->name,
            addressLine1: $venue->address_line1,
            postalCode: $venue->postal_code,
            city: $venue->city,
            isPrimary: (bool) $venue->pivot?->getAttribute('is_primary'),
            imageUrl: $picture['url'] ?? null,
            imageAlt: $picture['altText'] ?? null,
        );
    }
}
