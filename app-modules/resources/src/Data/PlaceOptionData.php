<?php

declare(strict_types=1);

namespace Konventix\Resources\Data;

use Spatie\LaravelData\Data;

/**
 * A place an organiser may put a claim or a seat on (#279): what the
 * placement dialog lists and the token API's place options answer.
 */
final class PlaceOptionData extends Data
{
    public function __construct(
        public readonly string $id,
        public readonly string $ref,
        public readonly string $label,
        public readonly ?string $zone,
        public readonly string $category,
    ) {}
}
