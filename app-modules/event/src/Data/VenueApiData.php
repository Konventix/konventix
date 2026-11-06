<?php

declare(strict_types=1);

namespace Konventix\Event\Data;

use Konventix\Event\Models\Venue;
use Spatie\LaravelData\Data;

/** A venue as the token API's writes answer it. */
final class VenueApiData extends Data
{
    public function __construct(
        public readonly string $id,
        public readonly string $slug,
        public readonly string $name,
    ) {}

    public static function ofModel(Venue $venue): self
    {
        return new self((string) $venue->id, $venue->slug, $venue->name);
    }
}
