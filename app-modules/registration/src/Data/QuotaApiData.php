<?php

declare(strict_types=1);

namespace Konventix\Registration\Data;

use Konventix\Registration\Models\Quota;
use Spatie\LaravelData\Data;

/**
 * A quota as the token API answers a create or an update (#738). Where the
 * answer also names the types the quota covers it is `QuotaCoverageApiData`.
 */
final class QuotaApiData extends Data
{
    public function __construct(
        public readonly string $id,
        public readonly string $name,
        public readonly int $capacity,
        public readonly int $consumed,
        public readonly ?string $resourceTypeId,
    ) {}

    public static function ofModel(Quota $quota): self
    {
        return new self($quota->getKey(), $quota->name, $quota->capacity, $quota->consumed, $quota->resource_type_id);
    }
}
